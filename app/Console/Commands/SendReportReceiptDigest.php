<?php

namespace App\Console\Commands;

use App\Mail\ReportEntryReceiptDigestMail;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends each employee ONE mail per run containing all report-entry receipts
 * recorded since the last send (see ReportEntryReceiptNotifier). Rows are marked
 * sent only after the mail goes out, so a failure is retried next run.
 */
class SendReportReceiptDigest extends Command
{
    protected $signature = 'reports:send-receipt-digest';

    protected $description = 'Email each employee one digest of their pending report-entry receipts';

    private const LABELS = [
        'pathology' => 'Pathology',
        'usg' => 'USG',
        'cardiology' => 'Cardiology (Echo)',
        'non_pathology' => 'Non-Pathology',
    ];

    public function handle(): int
    {
        $pending = DB::table('report_entry_receipts')
            ->whereNull('sent_at')
            ->orderBy('entered_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        foreach ($pending as $userId => $rows) {

            $ids = $rows->pluck('id')->all();

            try {
                $user = User::find($userId);

                if (!$user || empty($user->email)) {
                    Log::warning("Report receipt digest skipped: user #{$userId} missing or has no email.");
                    // Mark sent so they don't pile up forever.
                    DB::table('report_entry_receipts')->whereIn('id', $ids)->update(['sent_at' => now()]);
                    continue;
                }

                $seen = [];
                $receipts = [];

                foreach ($rows as $r) {
                    $key = $r->kind . ':' . $r->report_id;

                    $receipts[] = [
                        'kind_label' => self::LABELS[$r->kind] ?? $r->kind,
                        'report_id' => $r->report_id,
                        'invoice_no' => $r->invoice_no,
                        'patient' => $r->patient,
                        'items' => $r->items,
                        'action' => $r->action,
                        'entered_at' => $r->entered_at,
                        'hash' => $r->hash,
                        'fields' => json_decode($r->fields, true) ?: [],
                        'is_correction' => isset($seen[$key]),
                    ];

                    $seen[$key] = true;
                }

                Mail::to($user->email)->send(new ReportEntryReceiptDigestMail($user->name, $receipts));

                DB::table('report_entry_receipts')->whereIn('id', $ids)->update(['sent_at' => now()]);

            } catch (\Throwable $e) {
                Log::error("Report receipt digest failed for user #{$userId}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
