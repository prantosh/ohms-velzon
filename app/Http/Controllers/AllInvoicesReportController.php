<?php

namespace App\Http\Controllers;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AllInvoicesReportController extends Controller
{
    private const STAFF_ROLES = ['Admin', 'Supervisor', 'Employee'];

    private const INVOICE_TYPE_LABELS = [
        'DOCTOR_VISIT' => 'Doctor Visit',
        'DIAGNOSTIC' => 'Diagnostic',
        'OXYGEN_RENT' => 'Oxygen Concentrator/Cylinder Rental',
        'CONCENTRATOR_RENT' => 'Concentrator Rental',
        'AMBULANCE_RENT' => 'Ambulance Rental',
        'MEMBERSHIP_FEE' => 'Membership Fee',
        'OTHER_INCOME' => 'Income from Other Source',
    ];

    /**
     * The Type filter/dropdown splits the single DIAGNOSTIC invoice_type
     * into its two invoice_category values (Pathology/Non-Pathology) --
     * these aren't real invoice_type column values, tabQuery() translates
     * them into an invoice_type=DIAGNOSTIC + invoice_category filter.
     */
    private const FILTER_TYPE_OPTIONS = [
        'DOCTOR_VISIT' => 'Doctor Visit',
        'DIAGNOSTIC_PATHOLOGY' => 'Pathology',
        'DIAGNOSTIC_NON_PATHOLOGY' => 'Non-Pathology',
        'OXYGEN_RENT' => 'Oxygen Concentrator/Cylinder Rental',
        'CONCENTRATOR_RENT' => 'Concentrator Rental',
        'AMBULANCE_RENT' => 'Ambulance Rental',
        'MEMBERSHIP_FEE' => 'Membership Fee',
        'OTHER_INCOME' => 'Income from Other Source',
    ];

    private const PRINT_URL_PREFIXES = [
        'DOCTOR_VISIT' => '/doctor-visit-invoice/print/',
        'DIAGNOSTIC' => '/diagnostic-invoice/print/',
        'OXYGEN_RENT' => '/equipment-rental/print/',
        'CONCENTRATOR_RENT' => '/equipment-rental/print/',
        'AMBULANCE_RENT' => '/ambulance-rental/print/',
        'MEMBERSHIP_FEE' => '/membership-fee/print/',
        'OTHER_INCOME' => '/income/print/',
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

        $invoiceTypes = self::FILTER_TYPE_OPTIONS;

        return view('apps-all-invoices-report', compact('users', 'invoiceTypes'));
    }

    /*
    |--------------------------------------------------------------------------
    | LIST (shared by all 3 tabs via ?tab=all|pending|cancelled)
    |--------------------------------------------------------------------------
    */

    public function list(Request $request)
    {
        $request->validate([
            'date' => 'required|date',
            'tab' => 'required|in:all,pending,cancelled',
            'search' => 'nullable|string',
            'user_id' => 'nullable|string',
            'invoice_type' => 'nullable|in:' . implode(',', array_merge(['ALL'], array_keys(self::FILTER_TYPE_OPTIONS))),
        ]);

        if ($request->filled('user_id') && $request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $perPage = $request->get('per_page', 10);

        $invoices = $this->tabQuery($request)
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);

        $this->decorateRows($invoices->getCollection());

        return response()->json([
            'status' => true,
            'data' => $invoices->items(),
            'pagination' => [
                'current_page' => $invoices->currentPage(),
                'last_page' => $invoices->lastPage(),
                'total' => $invoices->total(),
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | PRINT (PDF of every invoice matching the loaded filters + active tab --
    | not just the current page)
    |--------------------------------------------------------------------------
    */

    public function print(Request $request)
    {
        // A busy day (~100 invoices, several pages, each repeating the
        // watermark/badge images) exceeds the 128M default under dompdf.
        ini_set('memory_limit', '512M');

        $request->validate([
            'date' => 'required|date',
            'tab' => 'required|in:all,pending,cancelled',
            'search' => 'nullable|string',
            'user_id' => 'nullable|string',
            'invoice_type' => 'nullable|in:' . implode(',', array_merge(['ALL'], array_keys(self::FILTER_TYPE_OPTIONS))),
        ]);

        if ($request->filled('user_id') && $request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        $rows = $this->tabQuery($request)->orderBy('created_at')->orderBy('id')->get();

        $this->decorateRows($rows);

        $billable = $rows->where('is_cancelled', false);

        $summary = [
            'count' => $rows->count(),
            'cancelled_count' => $rows->where('is_cancelled', true)->count(),
            'total_amount' => round((float) $billable->sum('total_amount'), 2),
            'paid_amount' => round((float) $billable->sum('paid_amount'), 2),
            'due_amount' => round((float) $billable->sum('due_amount'), 2),
        ];

        $filters = [
            'user' => 'All Users',
            'type' => 'All Types',
            'search' => trim((string) $request->search),
        ];

        if ($request->filled('user_id') && $request->user_id !== 'ALL') {
            $u = User::find($request->user_id);
            $filters['user'] = $u ? $u->name . ' (' . $u->role . ')' : 'All Users';
        }

        if ($request->filled('invoice_type') && $request->invoice_type !== 'ALL') {
            $filters['type'] = self::FILTER_TYPE_OPTIONS[$request->invoice_type] ?? $request->invoice_type;
        }

        $tabLabels = ['all' => 'All Invoices', 'pending' => 'Pending Invoices', 'cancelled' => 'Cancelled Invoices'];

        $date = Carbon::parse($request->date);

        $pdf = Pdf::loadView('apps-all-invoices-report-pdf', [
            'rows' => $rows,
            'summary' => $summary,
            'filters' => $filters,
            'tabLabel' => $tabLabels[$request->tab],
            'date' => $date,
        ]);

        $pdf->setPaper('A4', 'landscape');

        return $pdf->stream('All-Invoices-Report-' . $request->tab . '-' . $date->format('d-m-Y') . '.pdf');
    }

    /*
    |--------------------------------------------------------------------------
    | COUNTS (for the 3 tab badges, one date at a time)
    |--------------------------------------------------------------------------
    */

    public function counts(Request $request)
    {
        $request->validate([
            'date' => 'required|date',
            'search' => 'nullable|string',
            'user_id' => 'nullable|string',
            'invoice_type' => 'nullable|in:' . implode(',', array_merge(['ALL'], array_keys(self::FILTER_TYPE_OPTIONS))),
        ]);

        if ($request->filled('user_id') && $request->user_id !== 'ALL') {
            $request->validate(['user_id' => 'exists:users,id']);
        }

        return response()->json([
            'status' => true,
            'counts' => [
                'all' => (clone $this->tabQuery($request, 'all'))->count(),
                'pending' => (clone $this->tabQuery($request, 'pending'))->count(),
                'cancelled' => (clone $this->tabQuery($request, 'cancelled'))->count(),
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ROW DECORATION (shared by list() and print())
    |--------------------------------------------------------------------------
    */

    private function decorateRows($rows)
    {
        $userNames = DB::table('users')
            ->whereIn('id', $rows->pluck('created_by')->filter()->unique())
            ->pluck('name', 'id');

        return $rows->transform(function ($row) use ($userNames) {

            $row->invoice_date_fmt = $row->invoice_date
                ? Carbon::parse($row->invoice_date)->format('d-m-Y')
                : null;

            $row->collected_at_fmt = $row->created_at
                ? Carbon::parse($row->created_at)->format('d-m-Y h:i A')
                : null;

            $row->collected_time_fmt = $row->created_at
                ? Carbon::parse($row->created_at)->format('h:i A')
                : null;

            $row->invoice_type_label = $row->invoice_type === 'DIAGNOSTIC'
                ? ($row->invoice_category === 'PATHOLOGY' ? 'Pathology' : 'Non-Pathology')
                : (self::INVOICE_TYPE_LABELS[$row->invoice_type] ?? $row->invoice_type);

            $row->doctor_display = $row->doctor_name ?: ($row->referred_doctor ?: '-');

            $row->is_cancelled = $row->cancelled === 'Y';

            $row->is_pending = !$row->is_cancelled && (float) $row->due_amount > 0;

            $row->created_by_name = $userNames->get($row->created_by) ?? '-';

            $prefix = self::PRINT_URL_PREFIXES[$row->invoice_type] ?? null;

            $row->print_url = $prefix ? $prefix . $row->id : null;

            return $row;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | QUERY HELPER
    |--------------------------------------------------------------------------
    */

    private function tabQuery(Request $request, ?string $tabOverride = null)
    {
        $tab = $tabOverride ?? $request->tab;

        // Date matches EITHER the invoice's own date OR a payment collected
        // on that date (daily_transactions, e.g. a pending/due payment on an
        // older invoice). With a User selected: invoices that user created
        // on the date, plus invoices on which that user collected a payment
        // on the date.
        $date = $request->date;
        $userId = ($request->filled('user_id') && $request->user_id !== 'ALL') ? $request->user_id : null;

        $query = DB::table('invoices')->where(function ($q) use ($date, $userId) {
            $q->where(function ($q2) use ($date, $userId) {
                $q2->whereDate('invoices.invoice_date', $date);
                if ($userId) {
                    $q2->where('invoices.created_by', $userId);
                }
            })->orWhereIn('invoices.invoice_no', function ($sub) use ($date, $userId) {
                $sub->select('invoice_reference')
                    ->from('daily_transactions')
                    ->where('transaction_type', 'RECEIVED')
                    ->where('status', 'ACTIVE')
                    ->whereDate('transaction_date', $date);
                if ($userId) {
                    $sub->where('created_by', $userId);
                }
            });
        });

        if ($tab === 'pending') {

            $query->where('due_amount', '>', 0)
                ->where(function ($q) {
                    $q->whereNull('cancelled')->orWhere('cancelled', '!=', 'Y');
                });

        } elseif ($tab === 'cancelled') {

            $query->where('cancelled', 'Y');
        }
        // 'all' tab: every invoice for the day, cancelled or not, pending or not.

        if ($request->filled('search')) {

            $search = trim($request->search);

            $query->where(function ($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere('patient_name', 'like', "%{$search}%")
                    ->orWhere('patient_mobile_no', 'like', "%{$search}%");
            });
        }

        if ($request->filled('invoice_type') && $request->invoice_type !== 'ALL') {

            if ($request->invoice_type === 'DIAGNOSTIC_PATHOLOGY') {
                $query->where('invoice_type', 'DIAGNOSTIC')->where('invoice_category', 'PATHOLOGY');
            } elseif ($request->invoice_type === 'DIAGNOSTIC_NON_PATHOLOGY') {
                $query->where('invoice_type', 'DIAGNOSTIC')->where('invoice_category', 'NON_PATHOLOGY');
            } else {
                $query->where('invoice_type', $request->invoice_type);
            }
        }

        return $query;
    }
}
