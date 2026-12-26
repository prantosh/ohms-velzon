<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;
use App\Models\Specialisation;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;

use Carbon\Carbon;
class HomeController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Contracts\Support\Renderable
     */
    public function index(Request $request)
    {
        if ($request->path() == 'doctor') {

            $specialisations =
                Specialisation::orderBy('category')->get();

            return view(
                'apps-ecommerce-doctors',
                compact('specialisations')
            );
        }

        if ($request->path() == 'pages-profile-settings') {

            $profileUser = Auth::user();

            $loginHistory = \App\Models\LoginLog::where('user_id', $profileUser->id)
                ->orderByDesc('login_time')
                ->limit(10)
                ->get()
                ->map(function ($log) {

                    $parsed = $this->parseUserAgent($log->user_agent);

                    return [
                        'label' => $parsed['label'],
                        'icon' => $parsed['icon'],
                        'ip_address' => $log->ip_address,
                        'login_time_fmt' => $log->login_time ? Carbon::parse($log->login_time)->format('d M, Y h:i A') : null,
                        'logout_time_fmt' => $log->logout_time ? Carbon::parse($log->logout_time)->format('d M, Y h:i A') : null,
                        'still_active' => empty($log->logout_time),
                    ];
                });

            return view(
                'pages-profile-settings',
                [
                    'profileUser' => $profileUser,
                    'createdByName' => optional(User::find($profileUser->created_by))->name,
                    'updatedByName' => optional(User::find($profileUser->updated_by))->name,
                    'loginHistory' => $loginHistory,
                ]
            );
        }

        if (in_array($request->path(), ['auth-lockscreen-basic', 'auth-lockscreen-cover'])) {

            return view(
                $request->path(),
                ['lockUser' => Auth::user()]
            );
        }

        if (view()->exists($request->path())) {

            return view($request->path());
        }

        return abort(404);
    }

    /*
    |--------------------------------------------------------------------------
    | Login History Helper
    |--------------------------------------------------------------------------
    */

    private function parseUserAgent(?string $userAgent): array
    {
        $ua = $userAgent ?? '';

        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Unknown Browser',
        };

        $os = match (true) {
            str_contains($ua, 'Windows NT') => 'Windows',
            str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iOS') => 'iOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        $icon = match (true) {
            str_contains($ua, 'iPad') || (str_contains($ua, 'Android') && !str_contains($ua, 'Mobile')) => 'ri-tablet-line',
            str_contains($ua, 'iPhone') || (str_contains($ua, 'Android') && str_contains($ua, 'Mobile')) => 'ri-smartphone-line',
            default => 'ri-computer-line',
        };

        return [
            'label' => "{$browser} on {$os}",
            'icon' => $icon,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Unlock Screen
    |--------------------------------------------------------------------------
    */

    public function lockScreen()
    {
        session(['screen_locked' => true]);

        return redirect('auth-lockscreen-basic');
    }

    public function unlockScreen(Request $request)
    {
        $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (!Hash::check($request->get('password'), Auth::user()->password)) {
            return response()->json([
                'status' => false,
                'message' => 'Incorrect password. Please try again.'
            ]);
        }

        session(['screen_locked' => false]);

        return response()->json([
            'status' => true,
            'redirect' => url('/'),
        ]);
    }

    public function root()
    {
        $today = Carbon::today();

        /*
        |--------------------------------------------------------------------------
        | TODAY INVOICE SUMMARY
        |--------------------------------------------------------------------------
        */

        $todayInvoices = DB::table('invoices')
            ->selectRaw('
            invoice_type,
            COUNT(*) total_count,
            SUM(paid_amount) total_amount
        ')
            ->whereDate('invoice_date', $today)
            ->where(function ($q) {
                $q->whereNull('cancelled')
                    ->orWhere('cancelled', '!=', 'Y');
            })
            ->groupBy('invoice_type')
            ->get();


        $totalPatientsToday =
            DB::table('doctor_appointments')
                ->whereDate('appointment_date', today())
                ->count();
        $todayPathology =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'PAT001')
                ->count();

        $todayXray =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'XRY001')
                ->count();

        $todayUSG =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'USG001')
                ->count();

        $todayEndoscopy =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'END001')
                ->count();

        $todayDental =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'DEN001')
                ->count();

        $todayEye =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'EYE001')
                ->count();

        $todayCardiology =
            DB::table('invoice_details')
                ->whereDate('created_at', today())
                ->where('item_code', 'CRD001')
                ->count();
        $doctorChart =
            DB::table('doctor_appointments as da')
                ->join('doctors as d', 'da.doctor_id', '=', 'd.id')
                ->selectRaw('d.doctor_name, count(*) total')
                ->whereDate('appointment_date', today())
                ->groupBy('d.doctor_name')
                ->get();

        /*
        |--------------------------------------------------------------------------
        | TODAY INVOICES "BY ME" -- Admin sees this per-user instead
        |--------------------------------------------------------------------------
        | A non-Admin only ever sees their own collection figures ("By Me").
        | An Admin doesn't collect cash themselves, so instead of one
        | meaningless card for Admin's own (empty) figures, they see this
        | same card repeated once per staff member (Admin excluded, same
        | convention as liveUsers() below) who has actually logged in today
        | -- one table per person, not just a flat combined total, so it's
        | still possible to see who personally collected what.
        |--------------------------------------------------------------------------
        */

        $isAdmin = Auth::user()->role === 'Admin';

        $myInvoiceSummary = [];
        $allUserInvoiceSummaries = collect();
        $allEmployeesSummary = null;
        $pendingSettlements = collect();

        if ($isAdmin) {

            // Every employee still holding doctor money, whether or not they
            // have logged in today (the cards below only cover today's logins).
            $balances = app(\App\Http\Controllers\DoctorPayableByUserController::class)->pendingBalancesByUser();

            $pendingSettlements = DB::table('users')
                ->whereIn('id', array_keys($balances))
                ->where('role', '!=', 'Admin')
                ->get(['id', 'name'])
                ->map(fn ($u) => ['name' => $u->name, 'amount' => $balances[$u->id]])
                ->filter(fn ($u) => $u['amount'] > 0)
                ->sortByDesc('amount')
                ->values();

            $todayUserIds = DB::table('login_logs')
                ->join('users', 'users.id', '=', 'login_logs.user_id')
                ->whereDate('login_logs.login_time', $today)
                ->where('users.role', '!=', 'Admin')
                ->distinct()
                ->pluck('login_logs.user_id');

            $usersById = DB::table('users')
                ->whereIn('id', $todayUserIds)
                ->pluck('name', 'id');

            $allUserInvoiceSummaries = $usersById->map(function ($name, $userId) use ($today) {

                app(\App\Services\CashInHandService::class)->ensureFreshForToday($userId);

                return [
                    'user_id' => $userId,
                    'user_name' => $name,
                    'tiles' => $this->buildInvoiceSummaryTiles($userId, $today),
                    'cash_in_hand' => DB::table('users')->where('id', $userId)->value('cash_in_hand') ?? 0,
                    'non_cash_collection' => $this->nonCashCollectionForUser((int) $userId, $today),
                    'doctor_payable_pending' => app(\App\Http\Controllers\DoctorPayableByUserController::class)->pendingBalanceForUser($userId),
                    'doctor_payable_by_date' => app(\App\Http\Controllers\DoctorPayableByUserController::class)->pendingBalanceByCollectionDateForUser($userId),
                ];
            })->values();

            // Combined "All Employees" summary: sum of the per-user figures above.
            $allEmployeesSummary = null;
            if ($allUserInvoiceSummaries->isNotEmpty()) {
                $first = $allUserInvoiceSummaries->first()['tiles'];
                $combinedTiles = [];
                foreach ($first as $i => $tile) {
                    $tile['count'] = $allUserInvoiceSummaries->sum(fn ($u) => $u['tiles'][$i]['count']);
                    $tile['amount'] = $allUserInvoiceSummaries->sum(fn ($u) => $u['tiles'][$i]['amount']);
                    $combinedTiles[] = $tile;
                }
                $allEmployeesSummary = [
                    'tiles' => $combinedTiles,
                    'cash_in_hand' => $allUserInvoiceSummaries->sum('cash_in_hand'),
                    'non_cash_collection' => $allUserInvoiceSummaries->sum('non_cash_collection'),
                    'doctor_payable_pending' => $allUserInvoiceSummaries->sum('doctor_payable_pending'),
                    'doctor_payable_by_date' => $allUserInvoiceSummaries->pluck('doctor_payable_by_date')->flatten(1)
                        ->groupBy('date')->map(fn ($g, $d) => ['date' => $d, 'amount' => round($g->sum('amount'), 2)])
                        ->sortKeys()->values()->all(),
                    'employee_count' => $allUserInvoiceSummaries->count(),
                ];
            }

        } else {

            $myInvoiceSummary = $this->buildInvoiceSummaryTiles(Auth::id(), $today);
        }

        /*
        |--------------------------------------------------------------------------
        | TODAY COLLECTION
        |--------------------------------------------------------------------------
        */

        $todayCollection =
            DB::table('daily_transactions')
                ->whereDate('transaction_date', $today)
                ->sum('received_amount');

        /*
        |--------------------------------------------------------------------------
        | PENDING DUES
        |--------------------------------------------------------------------------
        */

        $pendingDue =
            DB::table('invoices')
                ->where('due_amount', '>', 0)
                ->sum('due_amount');

        /*
        |--------------------------------------------------------------------------
        | DOCTOR WISE APPOINTMENT SCHEDULE -- one row per doctor, one column
        | per day for the next 7 days (today + 6). Today additionally splits
        | into "Patients Booked" (appointments made, net of cancellations)
        | and "Patients Confirmed" (of those, how many have already turned
        | into an invoice) -- the remaining 6 days only show the booked
        | count, since nothing can be invoiced yet for a future date.
        |--------------------------------------------------------------------------
        */

        $scheduleDays = collect(range(0, 6))->map(function ($offset) use ($today) {

            $date = $today->copy()->addDays($offset);

            return [
                'date' => $date->toDateString(),
                'label' => $offset === 0
                    ? 'Today'
                    : ($offset === 1 ? 'Tomorrow' : $date->format('l')),
                'display_date' => $date->format('d/m/Y'),
            ];
        });

        $scheduleEndDate = $today->copy()->addDays(6)->toDateString();

        // Net booked count per doctor/day -- a cancelled slot no longer
        // counts as "booked".
        $bookedCounts = DB::table('doctor_appointments')
            ->whereBetween(DB::raw('DATE(appointment_date)'), [$today->toDateString(), $scheduleEndDate])
            ->where('appointment_status', '!=', 'Cancelled')
            ->select('doctor_id', DB::raw('DATE(appointment_date) as appt_date'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('doctor_id', 'appt_date')
            ->get()
            ->groupBy('doctor_id');

        // Of today's booked appointments, how many have already resulted in
        // an invoice (invoices.appointment_id ties an invoice back to the
        // exact appointment slot it was created from).
        $confirmedTodayCounts = DB::table('invoices')
            ->join('doctor_appointments', 'invoices.appointment_id', '=', 'doctor_appointments.id')
            ->whereDate('doctor_appointments.appointment_date', $today->toDateString())
            ->where(function ($q) {
                $q->whereNull('invoices.cancelled')
                    ->orWhere('invoices.cancelled', '!=', 'Y');
            })
            ->select('doctor_appointments.doctor_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('doctor_appointments.doctor_id')
            ->pluck('cnt', 'doctor_id');

        $doctorAppointments = DB::table('doctors')
            ->whereIn('id', $bookedCounts->keys())
            ->select('id', 'doctor_name', 'mobile_no')
            ->orderBy('doctor_name')
            ->get()
            ->map(function ($doctor) use ($bookedCounts, $confirmedTodayCounts, $scheduleDays) {

                $doctorBookedByDate = ($bookedCounts->get($doctor->id) ?? collect())
                    ->pluck('cnt', 'appt_date');

                return [
                    'doctor_name' => $doctor->doctor_name,
                    'mobile_no' => $doctor->mobile_no,
                    'confirmed_today' => $confirmedTodayCounts->get($doctor->id, 0),
                    'days' => $scheduleDays->map(function ($day) use ($doctorBookedByDate) {
                        return [
                            'label' => $day['label'],
                            'display_date' => $day['display_date'],
                            'booked' => $doctorBookedByDate->get($day['date'], 0),
                        ];
                    }),
                ];
            });

        /*
        |--------------------------------------------------------------------------
        | RECENT TRANSACTIONS
        |--------------------------------------------------------------------------
        */
        $todayDoctorCount =
            DB::table('doctor_appointments')
                ->whereDate('appointment_date', $today)
                ->distinct()
                ->count('doctor_id');

        $todayBookingCount =
            DB::table('doctor_appointments')
                ->whereDate('appointment_date', $today)
                ->count();

        // Today onward (same as schedule table)
        $futureDoctorCount =
            DB::table('doctor_appointments')
                ->whereDate('appointment_date', '>=', $today)
                ->distinct()
                ->count('doctor_id');

        $futureBookingCount =
            DB::table('doctor_appointments')
                ->whereDate('appointment_date', '>=', $today)
                ->count();
        $recentTransactions =
            DB::table('daily_transactions')
                ->orderByDesc('id')
                ->limit(10)
                ->get();

        // ensureFreshForToday() resets a stale (previous-day) balance to 0
        // right here if nothing has touched it yet today -- this is what
        // makes the reset correct even if the scheduled cash-in-hand:reset
        // command never actually fires (see that service's class doc).
        // Still just a plain column read after that -- cash_in_hand itself
        // is a running balance kept up to date by CashInHandService as
        // transactions happen, never summed from daily_transactions here.
        app(\App\Services\CashInHandService::class)->ensureFreshForToday(Auth::id());

        $cashInHand = DB::table('users')->where('id', Auth::id())->value('cash_in_hand') ?? 0;
        $nonCashCollection = $this->nonCashCollectionForUser((int) Auth::id(), $today);

        $doctorPayableByDate = $isAdmin
            ? []
            : app(\App\Http\Controllers\DoctorPayableByUserController::class)->pendingBalanceByCollectionDateForUser(Auth::id());

        $doctorPayablePending = $isAdmin
            ? 0
            : app(\App\Http\Controllers\DoctorPayableByUserController::class)->pendingBalanceForUser(Auth::id());

        // Gates the "Daily Cash Submission" shortcut beside each "Today's
        // Invoices By ..." heading -- same rule CheckPageAccess applies, so
        // the link is never shown to a role that would just get a 403.
        $canViewCashSubmission = $isAdmin || in_array(
            'cash-submission-report',
            \App\Models\RolePageAccess::where('role', Auth::user()->role)->value('page_access') ?? []
        );

        return view(
            'index',
            compact(
                'todayInvoices',
                'isAdmin',
                'canViewCashSubmission',
                'myInvoiceSummary',
                'allUserInvoiceSummaries',
                'allEmployeesSummary',
                'pendingSettlements',
                'cashInHand',
                'nonCashCollection',
                'doctorPayablePending',
                'doctorPayableByDate',
                'todayCollection',
                'pendingDue',
                'doctorAppointments',
                'scheduleDays',
                'recentTransactions',
                'totalPatientsToday',
                'doctorChart',
                'todayUSG',
                'todayXray',
                'todayPathology',
                'todayEndoscopy',
                'todayDental',
                'todayEye',
                'todayCardiology',
                'todayDoctorCount',
                'todayBookingCount',
                'futureDoctorCount',
                'futureBookingCount'
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | "Today's Invoices By Me" tile set, for one user
    |--------------------------------------------------------------------------
    | Scoped to WHO ACTUALLY COLLECTED the cash and WHEN
    | (daily_transactions.created_by + transaction_date), not to who raised
    | the invoice or the invoice's own date -- these tiles are labelled
    | "Collection", and a due/instalment payment is often collected by a
    | different staff member, on a different day, than whoever originally
    | created the invoice (same fix applied to CashLedgerService's
    | cash-submission figures, which this widget was previously inconsistent
    | with). Shared by both the non-Admin "By Me" card and each per-user card
    | Admin sees instead -- see root()'s TODAY INVOICES "BY ME" block.
    */

    /**
     * Today's non-cash collection (UPI/Card/etc.) for one user: RECEIVED rows
     * on non-cancelled invoices whose payment_mode isn't Cash -- the mirror of
     * what CashInHandService counts as cash.
     */
    private function nonCashCollectionForUser(int $userId, Carbon $today): float
    {
        return (float) DB::table('daily_transactions as dt')
            ->join('invoices as inv', 'inv.invoice_no', '=', 'dt.invoice_reference')
            ->where('dt.transaction_type', 'RECEIVED')
            ->where('dt.status', '!=', 'CANCELLED')
            ->whereDate('dt.transaction_date', $today)
            ->where('dt.created_by', $userId)
            ->where(function ($q) {
                $q->whereNull('dt.payment_mode')->orWhere('dt.payment_mode', '!=', 'Cash');
            })
            ->where(function ($q) {
                $q->whereNull('inv.cancelled')
                    ->orWhere('inv.cancelled', '!=', 'Y');
            })
            ->sum('dt.received_amount');
    }

    private function buildInvoiceSummaryTiles(int $userId, Carbon $today): array
    {
        $invoices = DB::table('daily_transactions as dt')
            ->join('invoices as inv', 'inv.invoice_no', '=', 'dt.invoice_reference')
            ->selectRaw('
            inv.invoice_type,
            COUNT(DISTINCT dt.invoice_reference) total_count,
            SUM(dt.received_amount) total_amount
        ')
            ->where('dt.transaction_type', 'RECEIVED')
            ->where('dt.status', '!=', 'CANCELLED')
            ->whereDate('dt.transaction_date', $today)
            ->where('dt.created_by', $userId)
            ->where(function ($q) {
                $q->whereNull('inv.cancelled')
                    ->orWhere('inv.cancelled', '!=', 'Y');
            })
            ->groupBy('inv.invoice_type')
            ->get();

        // Doctor Visit / Diagnostic / Oxygen+Concentrator come from
        // $invoices above (grouped by invoice_type); Refund and Doctor
        // Payment Made are separate money movements recorded on
        // daily_transactions, not on invoices at all (a refund/doctor
        // payment isn't itself an invoice row), so they're queried
        // independently here with the same today + created_by filtering
        // used for every other figure in this widget.
        $doctorVisitRow = $invoices->firstWhere('invoice_type', 'DOCTOR_VISIT');
        $diagnosticRow = $invoices->firstWhere('invoice_type', 'DIAGNOSTIC');

        $oxygenConcentratorCount = $invoices
            ->whereIn('invoice_type', ['OXYGEN_RENT', 'CONCENTRATOR_RENT'])
            ->sum('total_count');

        $oxygenConcentratorAmount = $invoices
            ->whereIn('invoice_type', ['OXYGEN_RENT', 'CONCENTRATOR_RENT'])
            ->sum('total_amount');

        $refunds = DB::table('daily_transactions')
            ->where('transaction_type', 'REFUND')
            ->whereDate('transaction_date', $today)
            ->where('created_by', $userId)
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw('COUNT(*) total_count, SUM(refund_amount) total_amount')
            ->first();

        $doctorPayments = DB::table('daily_transactions')
            ->where('transaction_type', 'PAYMENT')
            ->whereDate('transaction_date', $today)
            ->where('created_by', $userId)
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw('COUNT(*) total_count, SUM(doctor_payment_amount) total_amount')
            ->first();

        return [
            [
                'key' => 'doctor_visit',
                'label' => 'Doctor Visit Collection',
                'count' => $doctorVisitRow->total_count ?? 0,
                'amount' => $doctorVisitRow->total_amount ?? 0,
                'color' => 'primary',
                'icon' => 'ri-stethoscope-line',
                'amount_caption' => 'Collection',
            ],
            [
                'key' => 'diagnostic',
                'label' => 'Diagnostic Collection',
                'count' => $diagnosticRow->total_count ?? 0,
                'amount' => $diagnosticRow->total_amount ?? 0,
                'color' => 'success',
                'icon' => 'ri-test-tube-line',
                'amount_caption' => 'Collection',
            ],
            [
                'key' => 'oxygen',
                'label' => 'Oxygen/Concentrator Collection',
                'count' => $oxygenConcentratorCount,
                'amount' => $oxygenConcentratorAmount,
                'color' => 'warning',
                'icon' => 'ri-gas-station-line',
                'amount_caption' => 'Collection',
            ],
            [
                'key' => 'refund',
                'label' => 'Refund',
                'count' => $refunds->total_count ?? 0,
                'amount' => $refunds->total_amount ?? 0,
                'color' => 'danger',
                'icon' => 'ri-refund-2-line',
                'amount_caption' => 'Refunded',
            ],
            [
                'key' => 'doctor_payment',
                'label' => 'Doctor Payment Made',
                'count' => $doctorPayments->total_count ?? 0,
                'amount' => $doctorPayments->total_amount ?? 0,
                'color' => 'dark',
                'icon' => 'ri-hand-coin-line',
                'amount_caption' => 'Paid',
            ],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Drill-down rows behind one "Today's Invoices By ..." tile
    |--------------------------------------------------------------------------
    | Uses exactly the same filters as buildInvoiceSummaryTiles() (today +
    | daily_transactions.created_by, non-cancelled) so the modal's rows and
    | total always agree with the tile that was clicked. Non-Admins can only
    | open their own tiles.
    */

    public function tileDetails(Request $request)
    {
        $request->validate([
            'type' => 'required|in:doctor_visit,diagnostic,oxygen,refund,doctor_payment',
            'user_id' => 'required|integer',
        ]);

        $userId = (int) $request->user_id;

        if (Auth::user()->role !== 'Admin' && $userId !== (int) Auth::id()) {
            abort(403);
        }

        $type = $request->type;
        $today = Carbon::today();
        $isCollection = in_array($type, ['doctor_visit', 'diagnostic', 'oxygen'], true);

        $q = DB::table('daily_transactions as dt')
            ->leftJoin('invoices as inv', 'inv.invoice_no', '=', 'dt.invoice_reference')
            ->leftJoin('doctors as doc', 'doc.id', '=', 'inv.doctor_id')
            ->whereDate('dt.transaction_date', $today)
            ->where('dt.created_by', $userId)
            ->where('dt.status', '!=', 'CANCELLED')
            ->orderByDesc('dt.id');

        if ($isCollection) {
            $q->where('dt.transaction_type', 'RECEIVED')
                ->whereIn('inv.invoice_type', [
                    'doctor_visit' => ['DOCTOR_VISIT'],
                    'diagnostic' => ['DIAGNOSTIC'],
                    'oxygen' => ['OXYGEN_RENT', 'CONCENTRATOR_RENT'],
                ][$type])
                ->where(function ($w) {
                    $w->whereNull('inv.cancelled')->orWhere('inv.cancelled', '!=', 'Y');
                });
            $amountCol = 'dt.received_amount';
        } elseif ($type === 'refund') {
            $q->where('dt.transaction_type', 'REFUND');
            $amountCol = 'dt.refund_amount';
        } else {
            $q->where('dt.transaction_type', 'PAYMENT');
            $amountCol = 'dt.doctor_payment_amount';
        }

        $rows = $q->get([
            'dt.created_at as time',
            'dt.invoice_reference',
            'dt.patient_id',
            'dt.patient_name',
            'inv.patient_mobile_no',
            DB::raw("COALESCE(NULLIF(inv.doctor_name, ''), doc.doctor_name, NULLIF(inv.referred_name, '')) as doctor_name"),
            'inv.total_amount',
            'dt.payment_mode',
            'dt.reference_no',
            'dt.remarks',
            DB::raw("$amountCol as amount"),
        ])->map(function ($r) {
            $r->time = $r->time ? Carbon::parse($r->time)->format('h:i A') : '';
            return $r;
        });

        return response()->json([
            'status' => true,
            'rows' => $rows,
            'total' => (float) $rows->sum('amount'),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Live Users (for the dashboard marquee)
    |--------------------------------------------------------------------------
    | "Live" = latest login_log row per user has no logout_time recorded yet
    | -- the same "Still Active" signal already shown per-session on the
    | Profile Settings login-history page, just aggregated across users.
    */

    public function liveUsers()
    {
        $latestLoginIdPerUser = DB::table('login_logs')
            ->selectRaw('MAX(id) as id')
            ->groupBy('user_id');

        $liveUsers = DB::table('login_logs')
            ->joinSub($latestLoginIdPerUser, 'latest', 'latest.id', '=', 'login_logs.id')
            ->join('users', 'users.id', '=', 'login_logs.user_id')
            ->whereNull('login_logs.logout_time')
            ->whereNotIn('users.role', ['Admin', 'Supervisor'])
            ->orderBy('users.name')
            ->get(['users.id', 'users.name', 'users.avatar', 'users.user_image']);

        $liveUsers = $liveUsers->map(function ($user) {
            // user_image (set via the admin Users screen, UserController) is
            // how virtually every real staff photo actually gets set; avatar
            // (set via the self-service Profile screen, updateProfile() above)
            // is a separate field that UserController::store() explicitly
            // blanks to '' for every new user -- checking avatar alone (as
            // this did before) fell back to the generic placeholder for
            // almost everyone, even users with a real photo on file.
            $user->avatar_url = !empty($user->user_image)
                ? asset('uploads/users/' . $user->user_image)
                : (!empty($user->avatar)
                    ? asset('images/' . $user->avatar)
                    : asset('build/images/users/avatar-1.jpg'));
            return $user;
        });

        // Doctors on leave today = doctor_schedule_exceptions rows dated today.
        $doctorsOnLeave = DB::table('doctor_schedule_exceptions as e')
            ->join('doctors as d', 'd.id', '=', 'e.doctor_id')
            ->whereDate('e.exception_date', now()->toDateString())
            ->where('d.status', 'Active')
            ->orderBy('d.doctor_name')
            ->pluck('d.doctor_name')
            ->unique()
            ->values();

        return response()->json([
            'status' => true,
            'users' => $liveUsers->values(),
            'doctors_on_leave' => $doctorsOnLeave,
        ]);
    }

    /*Language Translation*/
    public function lang($locale)
    {
        if ($locale) {
            App::setLocale($locale);
            Session::put('lang', $locale);
            Session::save();
            return redirect()->back()->with('locale', $locale);
        } else {
            return redirect()->back();
        }
    }

    private const USER_MODULE_CODE = 'USER';

    public function updateProfile(Request $request, $id, AuditService $auditService)
    {
        if ((int) $id !== (int) Auth::id()) {
            abort(403);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'unique:users,email,' . $id],
            'mobile_no' => ['nullable', 'string', 'max:10'],
            'date_of_joining' => ['nullable', 'string'],
            'date_of_birth' => ['nullable', 'string'],
            'gender' => ['nullable', 'in:Male,Female,Other'],
            'aadhar_no' => ['nullable', 'string', 'max:20'],
            'pan_no' => ['nullable', 'string', 'max:10'],
            'qualification' => ['nullable', 'string', 'max:50'],
            'blood_group' => ['nullable', 'string', 'max:5'],
            'father_name' => ['nullable', 'string', 'max:100'],
            'guardian_name' => ['nullable', 'string', 'max:100'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'emergency_mobile_no' => ['nullable', 'string', 'max:10'],
            'bank_ac_no' => ['nullable', 'string', 'max:20'],
            'bank_name' => ['nullable', 'string', 'max:50'],
            'bank_branch' => ['nullable', 'string', 'max:50'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:1024'],
        ]);

        $user = User::find($id);

        $oldData = collect($user->only($user->getFillable()))->except('password')->toArray();

        $user->name = $request->get('name');
        $user->email = $request->get('email');
        $user->mobile_no = $request->get('mobile_no');
        $user->gender = $request->get('gender');
        $user->aadhar_no = $request->get('aadhar_no');
        $user->pan_no = $request->get('pan_no');
        $user->qualification = $request->get('qualification');
        $user->blood_group = $request->get('blood_group');
        $user->father_name = $request->get('father_name');
        $user->guardian_name = $request->get('guardian_name');
        $user->present_address = $request->get('present_address');
        $user->permanent_address = $request->get('permanent_address');
        $user->emergency_mobile_no = $request->get('emergency_mobile_no');
        $user->bank_ac_no = $request->get('bank_ac_no');
        $user->bank_name = $request->get('bank_name');
        $user->bank_branch = $request->get('bank_branch');

        foreach (['date_of_joining', 'date_of_birth'] as $dateField) {

            if ($request->filled($dateField)) {

                try {
                    $user->{$dateField} = \Carbon\Carbon::parse($request->get($dateField))->format('Y-m-d');
                } catch (\Exception $e) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        $dateField => 'The ' . str_replace('_', ' ', $dateField) . ' is not a valid date.',
                    ]);
                }
            }
        }

        if ($request->file('avatar')) {

            try {

                $avatar = $request->file('avatar');
                $avatarName = time() . '.' . $avatar->getClientOriginalExtension();

                $avatarPath = public_path('/images/');
                if (!is_dir($avatarPath)) {
                    mkdir($avatarPath, 0755, true);
                }

                $avatar->move($avatarPath, $avatarName);
                $user->avatar = $avatarName;

                // Keep the Users master dashboard (which reads user_image) in sync
                // with the photo uploaded here.
                $userImageDir = public_path('uploads/users');
                if (!is_dir($userImageDir)) {
                    mkdir($userImageDir, 0755, true);
                }
                copy($avatarPath . $avatarName, $userImageDir . '/' . $avatarName);
                $user->user_image = $avatarName;

            } catch (\Exception $e) {

                // A folder-permission problem here must not also wipe out
                // the rest of this save (name/email/etc. were already valid
                // and about to be persisted below) -- log it for the admin
                // to investigate and tell the user plainly what happened,
                // instead of leaking a raw exception as an unhandled 500.
                \Log::error('Profile picture upload failed: ' . $e->getMessage());

                return response()->json([
                    'status' => false,
                    'message' => 'Could not save the profile picture (a server folder permission issue). '
                        . 'Your other profile details were not saved -- please try again without a picture, '
                        . 'or contact the administrator.',
                ], 500);
            }
        }

        $user->save();

        $auditService->logUpdate(
            self::USER_MODULE_CODE,
            $user,
            $oldData,
            collect($user->only($user->getFillable()))->except('password')->toArray(),
            'User profile self-updated'
        );

        return response()->json([
            'status' => true,
            'message' => 'Profile updated successfully!'
        ]);
    }

    public function updatePassword(Request $request, $id, AuditService $auditService)
    {
        if ((int) $id !== (int) Auth::id()) {
            abort(403);
        }

        $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        if (!Hash::check($request->get('current_password'), Auth::user()->password)) {
            return response()->json([
                'status' => false,
                'message' => 'Your current password does not match the password you provided. Please try again.'
            ]);
        }

        $user = User::find($id);
        $user->password = Hash::make($request->get('password'));
        $user->save();

        $auditService->logAction(
            self::USER_MODULE_CODE,
            $user,
            \App\Models\AuditLog::ACTION_CUSTOM,
            'User self-updated their password'
        );

        return response()->json([
            'status' => true,
            'message' => 'Password updated successfully!'
        ]);
    }
}
