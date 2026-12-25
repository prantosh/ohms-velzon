<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;

class DoctorPayableByUserController extends Controller
{
    private const STAFF_ROLES = ['Admin', 'Supervisor', 'Employee'];

    private const INVOICE_TYPE_LABELS = [
        'DOCTOR_VISIT' => 'Doctor Consultation',
        'DIAGNOSTIC' => 'Diagnostic',
    ];

    private const RANGE_LABELS = [
        '3' => 'Last 3 Days',
        '7' => 'Last 7 Days',
        '30' => 'Last 30 Days',
        '6m' => 'Last 6 Months',
        'all' => 'All Time',
    ];

    /*
    |--------------------------------------------------------------------------
    | VIEW
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        $users = User::whereIn('role', self::STAFF_ROLES)
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        return view('apps-doctor-payable-by-user', compact('users'));
    }

    /*
    |--------------------------------------------------------------------------
    | LIST
    |--------------------------------------------------------------------------
    */

    public function list(Request $request)
    {
        $request->validate([
            'user_id' => 'required',
            'range' => 'nullable|in:3,7,30,6m,all',
            'date' => 'nullable|date',
        ]);

        if ($request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $result = $this->buildDashboard($request->user_id, $request->range ?: '30', $request->date);

        return response()->json(array_merge(['status' => true], $result));
    }

    /*
    |--------------------------------------------------------------------------
    | PRINT (PDF)
    |--------------------------------------------------------------------------
    */

    public function print(Request $request)
    {
        $request->validate([
            'user_id' => 'required',
            'range' => 'nullable|in:3,7,30,6m,all',
            'date' => 'nullable|date',
        ]);

        if ($request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $result = $this->buildDashboard($request->user_id, $request->range ?: '30', $request->date);

        $isAllUsers = $request->user_id === 'ALL';

        $userLabel = $isAllUsers
            ? 'All Users'
            : optional(User::find($request->user_id))->name;

        // Without a specific $date, the printed slip is a pending payout
        // worksheet only -- settled payables are already paid and don't
        // need to be printed for an open-ended range. Drilling into one
        // specific day (from the daily summary's "Show Detail") is the
        // opposite case -- the whole point is a printable record of what
        // was actually settled that day, so the Settled section is
        // included then.
        $pdf = Pdf::loadView(
            'apps-doctor-payable-by-user-pdf',
            [
                'userLabel' => $userLabel,
                'isAllUsers' => $isAllUsers,
                'rangeLabel' => $request->date ? $result['date_fmt'] : $result['range_label'],
                'pending' => $result['pending'],
                'settled' => $result['settled'],
                'showSettled' => (bool) $request->date,
                'summary' => $result['summary'],
                'printedBy' => optional(auth()->user())->name,
            ]
        );

        $fileName = 'Doctor-Payable-By-User-' .
            str_replace(' ', '-', $userLabel ?? 'User') .
            '-' . now()->format('d-m-Y') . '.pdf';

        return $pdf->stream($fileName);
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    private function buildDashboard($userId, $range, $date = null): array
    {
        $isAllUsers = $userId === 'ALL';

        $userMap = User::whereIn('role', self::STAFF_ROLES)->pluck('name', 'id');

        /*
        |----------------------------------------------------------------
        | UNSETTLED / PENDING. Split in two:
        |   - collected: doctor-inclusive amount already in a specific
        |     user's hand (due_amount = 0) -- attributed to that collector.
        |   - not yet collected (due_amount > 0): nobody's responsibility
        |     yet, so only surfaced in the "ALL Users" view with a
        |     "COLLECTION DUE" marker instead of a name -- never attributed
        |     to a specific user's filtered view (see DoctorSettlementController
        |     for the same collected-vs-created distinction).
        | $date (the "Show Detail" drill-down from the daily summary) scopes
        | this to payables CREATED that day -- see buildDailySummaryRows()'s
        | comment for why created_at is the shared date basis for both
        | settled and unsettled.
        |----------------------------------------------------------------
        */

        $pendingQuery = $this->pendingBaseQuery($userId, $isAllUsers);

        if ($date) {
            $pendingQuery->whereDate('doctor_payables.created_at', $date);
        }

        $pending = $pendingQuery
            ->orderByDesc('doctor_payables.created_at')
            ->get([
                'doctor_payables.id', 'doctor_payables.payable_no', 'doctor_payables.invoice_id',
                'doctor_payables.invoice_no', 'doctor_payables.invoice_type', 'doctor_payables.doctor_name',
                'doctor_payables.patient_name', 'doctor_payables.item_description', 'doctor_payables.gross_amount',
                'doctor_payables.payable_amount', 'doctor_payables.paid_amount', 'doctor_payables.payment_status',
                'doctor_payables.created_at',
                'invoices.due_amount',
                DB::raw('COALESCE(invoices.doctor_amount_collected_by, fc.final_collector_id) as created_by'),
            ])
            ->map(function ($row) use ($userMap) {
                $row->category = self::INVOICE_TYPE_LABELS[$row->invoice_type] ?? $row->invoice_type;
                $row->balance_amount = round((float) $row->payable_amount - (float) $row->paid_amount, 2);
                $row->created_at_fmt = Carbon::parse($row->created_at)->format('d-m-Y h:i A');

                if ((float) $row->due_amount > 0) {
                    $row->collection_due = true;
                    $row->user_name = 'COLLECTION DUE';
                } else {
                    $row->collection_due = false;
                    $row->user_name = $userMap[$row->created_by] ?? '-';
                }

                $this->attachPrintInfo($row);
                return $row;
            });

        /*
        |----------------------------------------------------------------
        | SETTLED (payment_status PAID). $date (the "Show Detail" drill-down)
        | scopes this to payables CREATED that day -- same created_at basis
        | as the unsettled query above, so both lists on a "Show Detail"
        | page describe the same day's business, not two different date
        | concepts. Without a $date, falls back to the range cutoff against
        | last_settlement_date (unused by the current UI, kept only for any
        | other caller of buildDashboard()).
        |----------------------------------------------------------------
        */

        $settledQuery = $this->settledBaseQuery($userId, $isAllUsers);

        if ($date) {
            $settledQuery->whereDate('doctor_payables.created_at', $date);
        } elseif ($cutoff = $this->rangeCutoff($range)) {
            $settledQuery->where('doctor_payables.last_settlement_date', '>=', $cutoff);
        }

        $settled = $settledQuery
            ->orderByDesc('doctor_payables.last_settlement_date')
            ->get([
                'doctor_payables.id', 'doctor_payables.payable_no', 'doctor_payables.invoice_id',
                'doctor_payables.invoice_no', 'doctor_payables.invoice_type', 'doctor_payables.doctor_name',
                'doctor_payables.patient_name', 'doctor_payables.item_description', 'doctor_payables.gross_amount',
                'doctor_payables.payable_amount', 'doctor_payables.paid_amount', 'doctor_payables.last_settlement_id',
                'doctor_payables.last_settlement_no', 'doctor_payables.last_settlement_date',
                'doctor_payables.settlement_count',
                DB::raw('COALESCE(invoices.doctor_amount_collected_by, fc.final_collector_id) as created_by'),
            ])
            ->map(function ($row) use ($userMap) {
                $row->category = self::INVOICE_TYPE_LABELS[$row->invoice_type] ?? $row->invoice_type;
                $row->last_settlement_date_fmt = $row->last_settlement_date
                    ? Carbon::parse($row->last_settlement_date)->format('d-m-Y')
                    : '-';
                $row->user_name = $userMap[$row->created_by] ?? '-';
                $row->voucher_url = $row->last_settlement_id
                    ? route('doctor-settlement.pdf', $row->last_settlement_id)
                    : null;
                $this->attachPrintInfo($row);
                return $row;
            });

        return [
            'is_all_users' => $isAllUsers,
            'range' => $range,
            'range_label' => self::RANGE_LABELS[$range] ?? self::RANGE_LABELS['30'],
            'date' => $date,
            'date_fmt' => $date ? Carbon::parse($date)->format('d-m-Y') : null,
            'pending' => $pending->values(),
            'settled' => $settled->values(),
            'summary' => [
                'pending_count' => $pending->count(),
                'pending_payable_amount' => round($pending->sum('payable_amount'), 2),
                'pending_balance_amount' => round($pending->sum('balance_amount'), 2),
                'settled_count' => $settled->count(),
                'settled_amount' => round($settled->sum('paid_amount'), 2),
            ],
        ];
    }

    /**
     * Total still owed to doctors out of money this user has already
     * collected -- the same unsettled balance this page shows for one user
     * (pendingBaseQuery(), all dates), surfaced next to Cash In Hand on the
     * home dashboard.
     */
    public function pendingBalanceForUser($userId): float
    {
        return round((float) $this->pendingBaseQuery($userId, false)
            ->sum(DB::raw('doctor_payables.payable_amount - doctor_payables.paid_amount')), 2);
    }

    /**
     * pendingBalanceForUser() for every user at once, as [user id => amount].
     * One query: asking user by user repeats the collector subquery over all
     * daily_transactions each time.
     */
    public function pendingBalancesByUser(): array
    {
        return $this->pendingBaseQuery('ALL', true)
            ->where('invoices.due_amount', 0)
            ->selectRaw('COALESCE(invoices.doctor_amount_collected_by, fc.final_collector_id) as collector_id')
            ->selectRaw('SUM(doctor_payables.payable_amount - doctor_payables.paid_amount) as amount')
            ->groupBy('collector_id')
            ->pluck('amount', 'collector_id')
            ->map(fn($amount) => round((float) $amount, 2))
            ->all();
    }

    /**
     * Same pending balance as pendingBalanceForUser(), split by the date the
     * money was COLLECTED (final RECEIVED transaction), not the invoice date.
     * Returns [['date' => 'Y-m-d', 'amount' => float], ...] oldest first.
     */
    public function pendingBalanceByCollectionDateForUser($userId): array
    {
        return $this->pendingBaseQuery($userId, false)
            ->selectRaw('DATE(fc.final_collected_at) as collected_on')
            ->selectRaw('SUM(doctor_payables.payable_amount - doctor_payables.paid_amount) as amount')
            ->groupBy('collected_on')
            ->orderBy('collected_on')
            ->get()
            ->map(fn ($r) => ['date' => $r->collected_on, 'amount' => round((float) $r->amount, 2)])
            ->filter(fn ($r) => $r['amount'] > 0)
            ->values()
            ->all();
    }

    /**
     * The Settled base query (join + user filter), shared by buildDashboard()
     * and dailySummary() -- date/range scoping is applied by each caller on
     * top of this.
     */
    private function settledBaseQuery($userId, bool $isAllUsers)
    {
        $query = DB::table('doctor_payables')
            ->join('invoices', 'doctor_payables.invoice_id', '=', 'invoices.id')
            ->joinSub(
                $this->finalCollectorSubquery(),
                'fc',
                'fc.invoice_reference',
                '=',
                'invoices.invoice_no'
            )
            ->where('invoices.due_amount', 0)
            // A cancelled invoice's doctor payment never happened in
            // substance, whatever its doctor_payables row still says --
            // cancellation doesn't currently update that row, so this must
            // be checked on the invoice itself.
            ->where('invoices.cancelled', '!=', 'Y')
            ->where('doctor_payables.payment_status', 'PAID');

        if (!$isAllUsers) {
            $query->whereRaw(
                'COALESCE(invoices.doctor_amount_collected_by, fc.final_collector_id) = ?',
                [$userId]
            );
        }

        return $query;
    }

    /**
     * The Unsettled/Pending base query (join + user filter), shared by
     * buildDashboard() and buildDailySummaryRows(). Mirrors settledBaseQuery()
     * but for payment_status PENDING/APPROVED -- see buildDashboard()'s own
     * comment for why the due_amount=0/COLLECTION DUE split only applies
     * when scoped to one user.
     */
    private function pendingBaseQuery($userId, bool $isAllUsers)
    {
        $query = DB::table('doctor_payables')
            ->join('invoices', 'doctor_payables.invoice_id', '=', 'invoices.id')
            ->joinSub(
                $this->finalCollectorSubquery(),
                'fc',
                'fc.invoice_reference',
                '=',
                'invoices.invoice_no'
            )
            ->whereIn('doctor_payables.payment_status', ['PENDING', 'APPROVED'])
            ->where('doctor_payables.payable_amount', '>', 0)
            // A cancelled invoice has no payable settlement left to make,
            // whatever its doctor_payables row still says -- cancellation
            // doesn't currently update that row, so this must be checked on
            // the invoice itself. Applies regardless of isAllUsers, unlike
            // the due_amount/collected_by filter below.
            ->where('invoices.cancelled', '!=', 'Y');

        if (!$isAllUsers) {
            $query->where('invoices.due_amount', 0)
                ->whereRaw(
                    'COALESCE(invoices.doctor_amount_collected_by, fc.final_collector_id) = ?',
                    [$userId]
                );
        }

        return $query;
    }

    private function rangeCutoff(?string $range): ?Carbon
    {
        return match ($range) {
            '3' => Carbon::now()->subDays(3)->startOfDay(),
            '7' => Carbon::now()->subDays(7)->startOfDay(),
            '30' => Carbon::now()->subDays(30)->startOfDay(),
            '6m' => Carbon::now()->subMonths(6)->startOfDay(),
            default => null,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | DAILY SUMMARY -- ONE ROW PER DATE, SETTLED + UNSETTLED SIDE BY SIDE
    |--------------------------------------------------------------------------
    */

    public function dailySummary(Request $request)
    {
        $request->validate([
            'user_id' => 'required',
            'range' => 'nullable|in:3,7,30,6m,all',
        ]);

        if ($request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $range = $request->range ?: '30';

        $rows = $this->buildDailySummaryRows($request->user_id, $range);

        return response()->json([
            'status' => true,
            'range' => $range,
            'range_label' => self::RANGE_LABELS[$range] ?? self::RANGE_LABELS['30'],
            'data' => $rows,
            'totals' => $this->totalsFromRows($rows),
        ]);
    }

    public function printDailySummary(Request $request)
    {
        $request->validate([
            'user_id' => 'required',
            'range' => 'nullable|in:3,7,30,6m,all',
        ]);

        if ($request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $range = $request->range ?: '30';

        $isAllUsers = $request->user_id === 'ALL';

        $userLabel = $isAllUsers
            ? 'All Users'
            : optional(User::find($request->user_id))->name;

        $rows = $this->buildDailySummaryRows($request->user_id, $range);
        $totals = $this->totalsFromRows($rows);

        $pdf = Pdf::loadView(
            'apps-doctor-payable-by-user-daily-summary-pdf',
            [
                'userLabel' => $userLabel,
                'isAllUsers' => $isAllUsers,
                'rangeLabel' => self::RANGE_LABELS[$range] ?? self::RANGE_LABELS['30'],
                'rows' => $rows,
                'totals' => $totals,
                'printedBy' => optional(auth()->user())->name,
            ]
        );

        $fileName = 'Doctor-Payable-Daily-Summary-' .
            str_replace(' ', '-', $userLabel ?? 'User') .
            '-' . now()->format('d-m-Y') . '.pdf';

        return $pdf->stream($fileName);
    }

    /**
     * One row per calendar date, settled and unsettled side by side.
     * Unsettled payables have no settlement date (they haven't been
     * settled yet), so created_at -- the date the payable itself was
     * generated, i.e. roughly the invoice/service date -- is the only
     * date both buckets share; using it for BOTH keeps a single date
     * column meaningful instead of mixing two different date concepts
     * under one row.
     */
    private function buildDailySummaryRows($userId, string $range): array
    {
        $isAllUsers = $userId === 'ALL';
        $cutoff = $this->rangeCutoff($range);

        $settledByDate = $this->settledBaseQuery($userId, $isAllUsers)
            ->when($cutoff, fn($q) => $q->where('doctor_payables.created_at', '>=', $cutoff))
            ->selectRaw('DATE(doctor_payables.created_at) as d')
            ->selectRaw('COUNT(*) as c')
            ->selectRaw('SUM(doctor_payables.paid_amount) as amt')
            ->groupBy(DB::raw('DATE(doctor_payables.created_at)'))
            ->get()
            ->keyBy('d');

        $unsettledByDate = $this->pendingBaseQuery($userId, $isAllUsers)
            ->when($cutoff, fn($q) => $q->where('doctor_payables.created_at', '>=', $cutoff))
            ->selectRaw('DATE(doctor_payables.created_at) as d')
            ->selectRaw('COUNT(*) as c')
            ->selectRaw('SUM(doctor_payables.payable_amount - doctor_payables.paid_amount) as amt')
            ->groupBy(DB::raw('DATE(doctor_payables.created_at)'))
            ->get()
            ->keyBy('d');

        return $settledByDate->keys()
            ->merge($unsettledByDate->keys())
            ->unique()
            ->sortDesc()
            ->map(function ($date) use ($settledByDate, $unsettledByDate) {

                $s = $settledByDate->get($date);
                $u = $unsettledByDate->get($date);

                return [
                    'date' => $date,
                    'date_fmt' => Carbon::parse($date)->format('d-m-Y'),
                    'settled_count' => $s ? (int) $s->c : 0,
                    'settled_amount' => $s ? round((float) $s->amt, 2) : 0,
                    'unsettled_count' => $u ? (int) $u->c : 0,
                    'unsettled_amount' => $u ? round((float) $u->amt, 2) : 0,
                ];
            })
            ->values()
            ->all();
    }

    private function totalsFromRows(array $rows): array
    {
        return [
            'settled_count' => array_sum(array_column($rows, 'settled_count')),
            'settled_amount' => round(array_sum(array_column($rows, 'settled_amount')), 2),
            'unsettled_count' => array_sum(array_column($rows, 'unsettled_count')),
            'unsettled_amount' => round(array_sum(array_column($rows, 'unsettled_amount')), 2),
        ];
    }

    /**
     * Mirrors DoctorSettlementController::finalCollectorSubquery() -- for a
     * given invoice, the doctor-inclusive amount belongs to whoever posted
     * the LATEST (final) RECEIVED transaction, used as a fallback for
     * invoices predating the invoices.doctor_amount_collected_by column.
     */
    private function finalCollectorSubquery()
    {
        $ranked = DB::table('daily_transactions')
            ->select('invoice_reference', 'operator_id', 'created_at')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY invoice_reference ORDER BY created_at DESC) as rn')
            ->where('transaction_type', 'RECEIVED')
            ->where('status', '!=', 'CANCELLED')
            ->whereNotNull('invoice_reference');

        return DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('rn', 1)
            ->select('invoice_reference', 'operator_id as final_collector_id', 'created_at as final_collected_at');
    }

    /**
     * Both diagnostic and doctor-visit invoice PDFs stream directly from a
     * GET request (DoctorVisitInvoiceController::printInvoice() -- no disk
     * save, no JSON wrapper, same as every other print action in this app;
     * see doctor-payable.init.js's .printDoctorVisitBtn handler for the
     * same fix already applied on the sibling Doctor Payable dashboard). A
     * plain URL is enough for either type -- no AJAX round-trip needed.
     */
    private function attachPrintInfo($row): void
    {
        if (empty($row->invoice_id)) {
            $row->print_url = null;
            return;
        }

        $row->print_url = $row->invoice_type === 'DIAGNOSTIC'
            ? route('diagnostic-invoice.print', $row->invoice_id)
            : route('doctor-visit-invoice.print', $row->invoice_id);
    }
}
