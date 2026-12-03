<?php

namespace App\Console\Commands;

use App\Models\DoctorPayable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off correction for diagnostic invoices raised BEFORE the partial
 * doctor-waiver feature, where the doctor later agreed to waive part of the
 * fee that the clinic had recorded as an ordinary additional discount.
 *
 * It re-labels that part: the patient-side figures (line amount, invoice total,
 * paid, due) are NOT touched -- the patient already paid them -- only the
 * doctor's payable is reduced and the invoice line/payable carry the waiver.
 *
 *   php artisan invoice:apply-legacy-doctor-waiver LAB/1226/089/0003 400 --from-discount
 *   (dry run)  add --apply to write.
 */
class ApplyLegacyDoctorWaiver extends Command
{
    protected $signature = 'invoice:apply-legacy-doctor-waiver
        {invoice_no : e.g. LAB/1226/089/0003}
        {amount : part of the doctor fee the doctor waived}
        {--item= : item_code_sub, needed only if the invoice has several doctor lines}
        {--from-discount : the same amount was recorded as an additional discount; move it from discount to waiver}
        {--apply : write the change (default is a dry run)}';

    protected $description = 'Record a doctor waiver on a pre-feature diagnostic invoice (doctor side only)';

    public function handle(): int
    {
        $amount = round((float) $this->argument('amount'), 2);

        $invoice = DB::table('invoices')->where('invoice_no', $this->argument('invoice_no'))->first();

        if (!$invoice || $invoice->invoice_type !== 'DIAGNOSTIC') {
            $this->error('Diagnostic invoice not found.');
            return self::FAILURE;
        }

        $lines = DB::table('invoice_details')
            ->where('invoice_no', $invoice->invoice_no)
            ->where('payment_value', '>', 0)
            ->when($this->option('item'), fn ($q, $i) => $q->where('item_code_sub', $i))
            ->get();

        if ($lines->count() !== 1) {
            $this->error('Expected exactly one doctor-fee line, found ' . $lines->count() . '. Use --item=.');
            return self::FAILURE;
        }

        $line = $lines->first();
        $fee = round((float) $line->payment_value, 2);
        $already = round((float) ($line->doctor_payment_waived_amount ?? 0), 2);

        $payable = DoctorPayable::where('invoice_id', $invoice->id)
            ->where('item_code_sub', $line->item_code_sub)
            ->first();

        $problems = [];

        if (!$payable) {
            $problems[] = 'No doctor payable row.';
        } elseif ($payable->payment_status !== DoctorPayable::STATUS_PENDING || (float) $payable->paid_amount > 0) {
            $problems[] = 'Payable is already part/fully settled -- cannot adjust.';
        }
        if ($amount <= 0 || $amount > $fee - $already) {
            $problems[] = 'Amount must be > 0 and at most the unwaived fee (' . number_format($fee - $already, 2) . ').';
        }
        if ($this->option('from-discount')
            && ($amount > (float) $line->additional_discount_amount || $amount > (float) $invoice->discount)) {
            $problems[] = 'Amount exceeds the recorded additional discount / invoice discount.';
        }

        if ($problems) {
            foreach ($problems as $p) {
                $this->error($p);
            }
            return self::FAILURE;
        }

        $newWaived = round($already + $amount, 2);
        $net = round($fee - $newWaived, 2);

        $this->table(['', 'Before', 'After'], [
            ['Line additional discount', $line->additional_discount_amount,
                $this->option('from-discount') ? $line->additional_discount_amount - $amount : $line->additional_discount_amount],
            ['Invoice discount', $invoice->discount,
                $this->option('from-discount') ? $invoice->discount - $amount : $invoice->discount],
            ['Line doctor waived', $already, $newWaived],
            ['Doctor payable', $payable->payable_amount, $net],
            ['Invoice doctor_payment_amount', $invoice->doctor_payment_amount,
                max(0, $invoice->doctor_payment_amount - $amount)],
            ['Line amount / invoice total / paid', "{$line->amount} / {$invoice->total_amount} / {$invoice->paid_amount}", 'unchanged'],
        ]);

        if (!$this->option('apply')) {
            $this->warn('Dry run -- nothing written. Add --apply to commit.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($invoice, $line, $payable, $amount, $newWaived, $net, $fee) {

            $lineUpdate = [
                'doctor_payment_waived_amount' => $newWaived,
                'doctor_payment_waived' => $newWaived >= $fee,
            ];

            if ($this->option('from-discount')) {
                $lineUpdate['additional_discount_amount'] = (float) $line->additional_discount_amount - $amount;
                DB::table('invoices')->where('id', $invoice->id)
                    ->update(['discount' => (float) $invoice->discount - $amount]);
            }

            DB::table('invoice_details')->where('id', $line->id)->update($lineUpdate);

            DB::table('invoices')->where('id', $invoice->id)->update([
                'doctor_payment_amount' => max(0, (float) $invoice->doctor_payment_amount - $amount),
            ]);

            $payable->payment_rate = $net;
            $payable->payable_amount = $net;
            $payable->waived_amount = $newWaived;
            $payable->remarks = trim(
                'Doctor waived ' . number_format($newWaived, 2) . ' of ' . number_format($fee, 2)
                . ' (legacy invoice, adjusted manually). ' . ($payable->remarks ?? '')
            );
            $payable->save();
        });

        $this->info('Done. Doctor payable is now ' . number_format($net, 2) . '.');

        return self::SUCCESS;
    }
}
