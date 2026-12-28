<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Support\DoctorPayableCancellation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VoidDuplicateDiagnosticInvoice extends Command
{
    protected $signature = 'invoices:void-duplicate
                            {duplicate : Invoice number to void}
                            {original : Invoice number it duplicates}
                            {--commit : Apply the change (default is a dry run)}';

    protected $description = 'Cancel a diagnostic invoice created by a repeated save, without any refund';

    public function handle(): int
    {
        $duplicate = Invoice::where('invoice_no', $this->argument('duplicate'))->first();
        $original = Invoice::where('invoice_no', $this->argument('original'))->first();

        if (!$duplicate || !$original || $duplicate->is($original)) {
            $this->error('Give two different, existing invoice numbers.');
            return self::FAILURE;
        }

        // Refuse anything that does not look exactly like a repeated save.
        $problems = [];

        foreach (['invoice_type', 'patient_id', 'created_by', 'total_amount'] as $field) {
            if ((string) $duplicate->$field !== (string) $original->$field) {
                $problems[] = "{$field} differs";
            }
        }

        if ($duplicate->invoice_type !== 'DIAGNOSTIC') {
            $problems[] = 'not a diagnostic invoice';
        }

        if ($duplicate->cancelled === 'Y' || $original->cancelled === 'Y') {
            $problems[] = 'one of them is already cancelled';
        }

        if (abs($duplicate->created_at->getTimestamp() - $original->created_at->getTimestamp()) > 10) {
            $problems[] = 'not created within 10 seconds of each other';
        }

        if ($this->ledger($duplicate)->exists()) {
            $problems[] = 'money is recorded against the duplicate';
        }

        if (!$this->ledger($original)->exists()) {
            $problems[] = 'no money is recorded against the original';
        }

        if ($this->lines($duplicate)->diff($this->lines($original))->isNotEmpty()) {
            $problems[] = 'the duplicate has tests the original does not';
        }

        $payables = DB::table('doctor_payables')->where('invoice_id', $duplicate->id)->get();

        if ($payables->contains('payment_status', 'PAID')) {
            $problems[] = 'a doctor has already been paid on the duplicate';
        }

        if ($problems) {
            $this->error('Not voided: ' . implode('; ', $problems) . '.');
            return self::FAILURE;
        }

        $this->line("{$duplicate->invoice_no} ({$duplicate->patient_name}, {$duplicate->total_amount}) duplicates {$original->invoice_no}");
        $this->table(
            ['Payable', 'Test', 'Amount', 'Status'],
            $payables->map(fn ($p) => [$p->payable_no, $p->item_description, $p->payable_amount, $p->payment_status])->all()
        );

        if (!$this->option('commit')) {
            $this->line('DRY RUN -- would mark the invoice cancelled (no refund) and cancel the payables above. Pass --commit to apply.');
            return self::SUCCESS;
        }

        if (!$duplicate->claimCancellation()) {
            $this->error('Already cancelled.');
            return self::FAILURE;
        }

        // No ledger entry, cash-in-hand change or refund: nothing was received.
        $duplicate->update([
            'status' => 'Cancelled',
            'cancelled' => 'Y',
            'cancelled_at' => now(),
            'cancellation_remarks' => "Duplicate of {$original->invoice_no} from a repeated save. No money received, no refund.",
        ]);

        DoctorPayableCancellation::cancelUnpaidForInvoice($duplicate->id);

        $this->info("{$duplicate->invoice_no} voided.");

        return self::SUCCESS;
    }

    private function ledger(Invoice $invoice)
    {
        return DB::table('daily_transactions')->where('invoice_reference', $invoice->invoice_no);
    }

    private function lines(Invoice $invoice)
    {
        return DB::table('invoice_details')->where('invoice_no', $invoice->invoice_no)->pluck('item_code_sub');
    }
}
