<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ReportWhatsappDueGate;
use App\Services\WhatsappResendService;
use App\Support\ChatbotSessionReport;
use App\Support\WhatsappMessageTypeRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class WhatsappMessageReportController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | VIEW
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        return view('apps-whatsapp-message-report');
    }

    /*
    |--------------------------------------------------------------------------
    | SUMMARY (date range, grouped by day)
    |--------------------------------------------------------------------------
    */

    public function summary(Request $request)
    {
        $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        $typeColumns = WhatsappMessageTypeRegistry::resolveTypeColumns();

        // HELD_DUE/RELEASED are an internal due-payment-hold bookkeeping
        // detail, not a real send attempt -- they're excluded here entirely
        // (see heldSummary()/heldDetail() for their own dedicated tab) so
        // this table stays simple: Total = Sent + Failed + Skipped, always.
        // The real message a release actually triggers is its own fresh
        // SENT row dated to the day it was released, so it's already
        // counted here as a normal send -- nothing from a release is lost
        // by excluding the HELD_DUE/RELEASED bookkeeping rows themselves.
        $raw = DB::table('whatsapp_message_logs')
            ->whereBetween(DB::raw('DATE(created_at)'), [$request->from_date, $request->to_date])
            ->whereNotIn('status', ['HELD_DUE', 'RELEASED'])
            ->selectRaw("
                DATE(created_at) as log_date,
                message_type,
                COUNT(*) as cnt,
                SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) as sent,
                SUM(CASE WHEN status = 'FAILED' THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'SKIPPED' THEN 1 ELSE 0 END) as skipped,
                SUM(CASE WHEN status = 'SENT' AND delivery_status IN ('DELIVERED', 'READ') THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'SENT' AND delivery_status = 'READ' THEN 1 ELSE 0 END) as is_read,
                SUM(CASE WHEN status = 'SENT' AND delivery_status = 'FAILED' THEN 1 ELSE 0 END) as not_delivered
            ")
            ->groupBy('log_date', 'message_type')
            ->orderBy('log_date')
            ->get();

        $byDate = $raw->groupBy('log_date');

        // WATI charges a chatbot session like one message, so each adds 1 to
        // Total (not to Sent/Failed/Skipped, which describe logged messages).
        // A day with sessions but no logged message still gets a row.
        $sessions = collect(ChatbotSessionReport::sessions($request->from_date, $request->to_date));
        $sessionsByDate = $sessions->groupBy('log_date');

        $rows = $byDate->keys()->merge($sessionsByDate->keys())->unique()->sort()->values()
            ->map(function ($logDate) use ($byDate, $sessionsByDate, $typeColumns) {
                $row = $this->buildSummaryRow($logDate, $byDate->get($logDate, collect()), $typeColumns);
                $row['chatbot'] = ChatbotSessionReport::totals($sessionsByDate->get($logDate, []));
                $row['total_count'] += $row['chatbot']['sessions'];

                return $row;
            });

        return response()->json([
            'status' => true,
            'type_columns' => collect($typeColumns)->map(fn($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'rows' => $rows,
            'grand_total' => $this->sumSummaryRows($rows, $typeColumns) + [
                'chatbot' => ChatbotSessionReport::totals($sessions),
            ],
        ]);
    }

    public function printSummary(Request $request)
    {
        $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        $result = json_decode($this->summary($request)->getContent(), true);

        $pdf = Pdf::loadView(
            'apps-whatsapp-message-summary-pdf',
            [
                'rows' => $result['rows'],
                'grandTotal' => $result['grand_total'],
                'typeColumns' => $result['type_columns'],
                'fromDate' => Carbon::parse($request->from_date),
                'toDate' => Carbon::parse($request->to_date),
                'printedBy' => optional(auth()->user())->name,
            ]
        );

        return $pdf->stream(
            'WhatsApp-Message-Summary-' .
            Carbon::parse($request->from_date)->format('d-m-Y') . '-to-' .
            Carbon::parse($request->to_date)->format('d-m-Y') . '.pdf'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DETAIL (single day, every message)
    |--------------------------------------------------------------------------
    */

    public function detail(Request $request, WhatsappResendService $resend)
    {
        $request->validate([
            'date' => 'required|date',
        ]);

        // The resend columns come from a migration; the report must keep working before it has run.
        $hasResend = Schema::hasColumn('whatsapp_message_logs', 'resent_at');

        $columns = ['id', 'invoice_no', 'patient_name', 'mobile_no', 'message_type', 'message_id', 'status', 'delivery_status', 'delivered_at', 'read_at', 'delivery_failed_at', 'delivery_failure_reason', 'response', 'created_at'];

        if ($hasResend) {
            array_push($columns, 'resent_at', 'resent_by');
        }

        $rows = DB::table('whatsapp_message_logs')
            ->whereDate('created_at', $request->date)
            ->whereNotIn('status', ['HELD_DUE', 'RELEASED'])
            ->orderBy('created_at')
            ->get($columns);

        $userNames = $hasResend
            ? User::whereIn('id', $rows->pluck('resent_by')->filter()->unique())->pluck('name', 'id')
            : collect();

        $rows = $rows->map(function ($row) use ($resend, $hasResend, $userNames) {
            $eligibility = $hasResend ? $resend->eligibility($row) : ['can' => false, 'note' => null];
            $resentAt = $row->resent_at ?? null;
            $resentBy = $row->resent_by ?? null;

            $row = $this->decorateDetailRow($row);

            $row->can_resend = $eligibility['can'];
            $row->resend_note = $eligibility['note'];
            $row->resent_info = $resentAt
                ? 'Resent ' . Carbon::parse($resentAt)->format('d-m-Y h:i A') . ($resentBy && isset($userNames[$resentBy]) ? ' by ' . $userNames[$resentBy] : '')
                : null;

            unset($row->resent_at, $row->resent_by);

            return $row;
        });

        $chatSessions = ChatbotSessionReport::sessions($request->date, $request->date);

        $summary = $this->sumDetailRows($rows);
        $summary['total_count'] += count($chatSessions);

        return response()->json([
            'status' => true,
            'rows' => $rows->values(),
            'summary' => $summary,
            'chat_sessions' => $chatSessions,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | RESEND a failed / not-delivered message (see WhatsappResendService)
    |--------------------------------------------------------------------------
    */

    public function resend(int $id, WhatsappResendService $resend)
    {
        if (!Schema::hasColumn('whatsapp_message_logs', 'resent_at')) {
            return response()->json(['status' => false, 'message' => 'Resend is not ready yet: run the pending database migration first.'], 409);
        }

        $row = DB::table('whatsapp_message_logs')->find($id);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Message not found.'], 404);
        }

        $eligibility = $resend->eligibility($row);

        if (!$eligibility['can']) {
            return response()->json(['status' => false, 'message' => $eligibility['note'] ?: 'This message cannot be resent.'], 422);
        }

        // Claim the row first (one atomic UPDATE) so a double click or two
        // staff at once cannot send twice. Released again if the send fails.
        $claimed = DB::table('whatsapp_message_logs')
            ->where('id', $id)->whereNull('resent_at')
            ->update(['resent_at' => now(), 'resent_by' => Auth::id()]);

        if (!$claimed) {
            return response()->json(['status' => false, 'message' => 'This message has just been resent by someone else.'], 409);
        }

        $result = $resend->resend($row);

        if (!$result['ok']) {
            DB::table('whatsapp_message_logs')->where('id', $id)->update(['resent_at' => null, 'resent_by' => null]);
        }

        Log::info('WhatsApp message resend', [
            'log_id' => $id,
            'type' => $row->message_type,
            'ref' => $row->invoice_no,
            'user_id' => Auth::id(),
            'ok' => $result['ok'],
        ]);

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    public function printDetail(Request $request)
    {
        $request->validate([
            'date' => 'required|date',
        ]);

        $result = json_decode($this->detail($request)->getContent(), true);

        $date = Carbon::parse($request->date);

        $pdf = Pdf::loadView(
            'apps-whatsapp-message-detail-pdf',
            [
                'rows' => $result['rows'],
                'summary' => $result['summary'],
                'chatSessions' => $result['chat_sessions'],
                'date' => $date,
                'printedBy' => optional(auth()->user())->name,
            ]
        );

        return $pdf->stream('WhatsApp-Message-Detail-' . $date->format('d-m-Y') . '.pdf');
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    /**
     * @param string $logDate
     * @param \Illuminate\Support\Collection $dayRows one row per message_type present on this date
     * @param array<string,string> $typeColumns full set of type columns to fill (0 where absent that day)
     *
     * Each type's breakdown mirrors the row-level Sent/Failed/Skipped
     * columns (not a single raw total) so the two always reconcile: summing
     * every type's 'sent' equals the row's own sent_count, and
     * sent+failed+skipped equals total_count at both the row and the
     * per-type level -- nothing left uncounted for an admin to be asked
     * to explain.
     */
    private function buildSummaryRow(string $logDate, $dayRows, array $typeColumns): array
    {
        $types = [];
        foreach ($typeColumns as $key => $label) {
            $match = $dayRows->firstWhere('message_type', $key);
            $types[$key] = [
                'sent' => $match ? (int) $match->sent : 0,
                'failed' => $match ? (int) $match->failed : 0,
                'skipped' => $match ? (int) $match->skipped : 0,
            ];
        }

        return [
            'log_date' => $logDate,
            'date_fmt' => Carbon::parse($logDate)->format('d-m-Y (D)'),
            'total_count' => (int) $dayRows->sum('cnt'),
            'sent_count' => (int) $dayRows->sum('sent'),
            'failed_count' => (int) $dayRows->sum('failed'),
            'skipped_count' => (int) $dayRows->sum('skipped'),
            // Delivery receipts (from WATI's webhook) -- a breakdown of Sent,
            // not part of the Total = Sent + Failed + Skipped reconciliation.
            'delivered_count' => (int) $dayRows->sum('delivered'),
            'read_count' => (int) $dayRows->sum('is_read'),
            'not_delivered_count' => (int) $dayRows->sum('not_delivered'),
            'types' => $types,
        ];
    }

    private function sumSummaryRows($rows, array $typeColumns): array
    {
        $totals = [
            'total_count' => (int) $rows->sum('total_count'),
            'sent_count' => (int) $rows->sum('sent_count'),
            'failed_count' => (int) $rows->sum('failed_count'),
            'skipped_count' => (int) $rows->sum('skipped_count'),
            'delivered_count' => (int) $rows->sum('delivered_count'),
            'read_count' => (int) $rows->sum('read_count'),
            'not_delivered_count' => (int) $rows->sum('not_delivered_count'),
        ];

        $types = [];
        foreach ($typeColumns as $key => $label) {
            $types[$key] = [
                'sent' => (int) $rows->sum(fn($row) => $row['types'][$key]['sent'] ?? 0),
                'failed' => (int) $rows->sum(fn($row) => $row['types'][$key]['failed'] ?? 0),
                'skipped' => (int) $rows->sum(fn($row) => $row['types'][$key]['skipped'] ?? 0),
            ];
        }
        $totals['types'] = $types;

        return $totals;
    }

    private function decorateDetailRow($row)
    {
        $row->type_label = WhatsappMessageTypeRegistry::label($row->message_type);
        $row->time_fmt = Carbon::parse($row->created_at)->format('h:i A');

        // Successful sends carry a large, mostly-irrelevant WATI contact
        // payload -- not useful in a report. Failed and skipped sends carry
        // the actual error/reason, which is the whole point of this column.
        $row->response_preview = in_array($row->status, ['FAILED', 'SKIPPED'])
            ? \Illuminate\Support\Str::limit((string) $row->response, 200)
            : null;

        unset($row->response);

        // Delivery receipt, only meaningful for messages WATI accepted.
        // NULL delivery_status on a SENT row = no receipt received (yet),
        // which is also every message sent before the webhook went live.
        if ($row->status === 'SENT') {
            $row->delivery_label = match ($row->delivery_status) {
                'READ' => 'Read',
                'DELIVERED' => 'Delivered',
                'FAILED' => 'Not Delivered',
                'SENT' => 'Sent (not yet on phone)',
                default => 'Awaiting receipt',
            };
        } else {
            $row->delivery_label = null;
        }

        $fmt = fn($value) => $value ? Carbon::parse($value)->format('d-m-Y h:i A') : null;
        $row->delivered_at_fmt = $fmt($row->delivered_at);
        $row->read_at_fmt = $fmt($row->read_at);
        $row->delivery_failed_at_fmt = $fmt($row->delivery_failed_at);

        return $row;
    }

    private function sumDetailRows($rows): array
    {
        return [
            'total_count' => $rows->count(),
            'sent_count' => $rows->where('status', 'SENT')->count(),
            'failed_count' => $rows->where('status', 'FAILED')->count(),
            'skipped_count' => $rows->where('status', 'SKIPPED')->count(),
            'delivered_count' => $rows->where('status', 'SENT')->whereIn('delivery_status', ['DELIVERED', 'READ'])->count(),
            'read_count' => $rows->where('status', 'SENT')->where('delivery_status', 'READ')->count(),
            'not_delivered_count' => $rows->where('status', 'SENT')->where('delivery_status', 'FAILED')->count(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | HELD & RELEASED -- a separate, admin-only view of the due-payment-hold
    | bookkeeping (HELD_DUE/RELEASED rows), kept entirely out of the main
    | Summary/Detail tabs above since it isn't a real send attempt. Same
    | day-wise -> item-wise shape as Summary/Detail for consistency.
    |--------------------------------------------------------------------------
    */

    public function heldSummary(Request $request)
    {
        $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        $rows = DB::table('whatsapp_message_logs')
            ->whereBetween(DB::raw('DATE(created_at)'), [$request->from_date, $request->to_date])
            ->whereIn('status', ['HELD_DUE', 'RELEASED'])
            ->selectRaw("
                DATE(created_at) as log_date,
                SUM(CASE WHEN status = 'HELD_DUE' THEN 1 ELSE 0 END) as held,
                SUM(CASE WHEN status = 'RELEASED' THEN 1 ELSE 0 END) as released
            ")
            ->groupBy('log_date')
            ->orderBy('log_date')
            ->get()
            ->map(fn($row) => [
                'log_date' => $row->log_date,
                'date_fmt' => Carbon::parse($row->log_date)->format('d-m-Y (D)'),
                'held_count' => (int) $row->held,
                'released_count' => (int) $row->released,
            ])
            ->values();

        return response()->json([
            'status' => true,
            'rows' => $rows,
            'grand_total' => [
                'held_count' => (int) $rows->sum('held_count'),
                'released_count' => (int) $rows->sum('released_count'),
            ],
        ]);
    }

    public function heldDetail(Request $request)
    {
        $request->validate([
            'date' => 'required|date',
        ]);

        $rows = DB::table('whatsapp_message_logs')
            ->whereDate('created_at', $request->date)
            ->whereIn('status', ['HELD_DUE', 'RELEASED'])
            ->orderBy('created_at')
            ->get(['invoice_no', 'patient_name', 'mobile_no', 'message_type', 'status', 'created_at', 'updated_at'])
            ->map(function ($row) {
                $row->type_label = WhatsappMessageTypeRegistry::label($row->message_type);
                $row->held_at_fmt = Carbon::parse($row->created_at)->format('d-m-Y h:i A');
                $row->released_at_fmt = $row->status === 'RELEASED'
                    ? Carbon::parse($row->updated_at)->format('d-m-Y h:i A')
                    : null;
                $row->due_amount_now = ReportWhatsappDueGate::dueAmount($row->invoice_no ?? '');
                return $row;
            });

        return response()->json([
            'status' => true,
            'rows' => $rows->values(),
            'summary' => [
                'held_count' => $rows->where('status', 'HELD_DUE')->count(),
                'released_count' => $rows->where('status', 'RELEASED')->count(),
            ],
        ]);
    }
}
