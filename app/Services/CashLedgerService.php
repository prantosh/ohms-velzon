<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\ReplacedInvoiceLines;

/**
 * Shared cash-reconciliation logic for a single staff user over a date
 * range (a single day is just $fromDate === $toDate). Originally lived
 * only in CashSubmissionReportController for a single day; extracted so
 * the Employee Performance Dashboard's multi-day, multi-employee view
 * can reuse the exact same formulas instead of a second implementation
 * that could quietly drift from this one.
 */
class CashLedgerService
{
    private const UNASSIGNED_GROUP_LABEL = 'Unassigned (No Reporting Group)';

    // DOCTOR_VISIT invoices/settlement items carry no invoice_details row and
    // no item_code of their own -- this is the one fixed invoice_item_masters
    // code for that whole invoice type, mirroring
    // ItemWiseSummaryReportController::DOCTOR_VISIT_ITEM_CODE (same DB, same
    // convention -- kept in sync deliberately, not coincidentally).
    private const DOCTOR_VISIT_ITEM_CODE = 'DOC001';

    private const UNCATEGORIZED_ITEM = 'Uncategorized';

    private const INVOICE_TYPE_LABELS = [
        'DOCTOR_VISIT' => 'Doctor Consultation',
        'DIAGNOSTIC' => 'Diagnostic',
        'OXYGEN_RENT' => 'Oxygen Concentrator/Cylinder Rental',
        'CONCENTRATOR_RENT' => 'Concentrator Rental',
        'AMBULANCE_RENT' => 'Ambulance Rental',
        'MEMBERSHIP_FEE' => 'Membership Fee',
        'OTHER_INCOME' => 'Income from Other Source',
    ];

    /**
     * Only DIAGNOSTIC invoices get itemized invoice_details rows (real lab
     * test line items). Every other invoice type never writes to
     * invoice_details at all, so allocateLedgerToReportingGroups() would
     * always dump them into "Unassigned" for lack of a line item to key
     * off of. These are each invoice type's single canonical
     * invoice_item_masters code (mirrors DoctorPayableController's DOC002
     * doctor-visit code and the MEM001/DON001 convention already used
     * elsewhere), used as a stand-in item_code so the reporting-group
     * lookup has something to match against.
     */
    private const FALLBACK_ITEM_CODE_BY_INVOICE_TYPE = [
        'DOCTOR_VISIT' => 'DOC001',
        'OXYGEN_RENT' => 'OXY001',
        'CONCENTRATOR_RENT' => 'CON001',
        'AMBULANCE_RENT' => 'AMB001',
        'MEMBERSHIP_FEE' => 'MEM001',
        'OTHER_INCOME' => 'DON001',
    ];

    // The Dental/Eye grouping below applies only to transactions dated on or
    // after this day, so slips for earlier dates still print as they did.
    private const DOCTOR_VISIT_SPECIALISATION_GROUPING_FROM = '2026-11-01';

    // doctors.specialisation_code (specialisations.id) -> the item_code whose
    // reporting group should receive that doctor's visit invoices.
    private const DOCTOR_VISIT_ITEM_CODE_BY_SPECIALISATION = [
        4 => 'DEN001',  // DENTAL
        15 => 'EYE001', // EYE
        16 => 'EYE001', // OPTOMETRY -- reported with Eye
    ];

    /**
     * Aggregate-only totals for one user over a date range -- no per-line
     * ledger, no group breakdown. Used where many users are summarized at
     * once (the performance dashboard's list view) and building the full
     * line-by-line ledger for every one of them would be wasteful.
     */
    public function buildSummary($userId, string $fromDate, string $toDate): array
    {
        // "Invoices Created" (User History) / "Invoices" (Employee
        // Performance) is deliberately still scoped to invoices THIS user
        // raised, by invoice_date -- a distinct metric from the cash
        // figures below, which is about who is actually holding the cash,
        // not who raised the invoice it came from.
        $invoiceQuery = DB::table('invoices')
            ->where('created_by', $userId)
            ->whereBetween('invoice_date', [$fromDate, $toDate]);

        $invoiceCount = (clone $invoiceQuery)->count();

        // Cash vs non-cash, and WHO actually holds it, is determined per
        // PAYMENT EVENT (daily_transactions.created_by + transaction_date),
        // NOT by which invoice it was collected against. A due/instalment
        // payment is very often collected by a different staff member, on a
        // different day, than whoever originally raised the invoice --
        // scoping by invoice ownership/invoice_date would silently credit
        // that cash to the wrong person's (or day's) submission entirely.
        // BINARY forces the same case-sensitive comparison used throughout
        // this file (MySQL's default collation treats 'Cash' and 'CASH' as
        // equal).
        $receivedByMode = DB::table('daily_transactions')
            ->where('transaction_type', 'RECEIVED')
            ->where('status', 'ACTIVE')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->select(
                DB::raw('SUM(CASE WHEN BINARY payment_mode = \'Cash\' THEN received_amount ELSE 0 END) as cash_total'),
                DB::raw('SUM(CASE WHEN BINARY payment_mode != \'Cash\' OR payment_mode IS NULL THEN received_amount ELSE 0 END) as non_cash_total')
            )
            ->first();

        $cashCollected = $receivedByMode->cash_total ?? 0;
        $nonCashCollected = $receivedByMode->non_cash_total ?? 0;

        // Every refund, regardless of payment_mode -- a cancelled invoice's
        // refund is always physically handed back in cash by whoever
        // cancels it, no matter how the original payment was collected, so
        // payment_mode on a REFUND row reflects the ORIGINAL payment, not
        // how the refund itself was disbursed (see CashInHandService's own
        // doc comment for the same rule).
        $cashRefunded = DB::table('daily_transactions')
            ->where('transaction_type', 'REFUND')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->sum('refund_amount');

        $cashPaidToDoctors = DB::table('doctor_settlement_items')
            ->join('doctor_settlements', 'doctor_settlements.id', '=', 'doctor_settlement_items.settlement_id')
            ->where('doctor_settlements.payment_mode', 'CASH')
            ->where('doctor_settlements.status', '!=', 'CANCELLED')
            ->where('doctor_settlements.created_by', $userId)
            ->whereBetween('doctor_settlements.settlement_date', [$fromDate, $toDate])
            ->sum('doctor_settlement_items.settlement_amount');

        $cashCollected = round((float) $cashCollected, 2);
        $cashRefunded = round((float) $cashRefunded, 2);
        $cashPaidToDoctors = round((float) $cashPaidToDoctors, 2);

        // Outstanding balance across this user's own invoices in the range --
        // used by User History's "Pending Payments" column. Additive only;
        // every other existing caller of buildSummary() ignores unknown keys.
        $dueAmount = round((float) (clone $invoiceQuery)->sum('due_amount'), 2);

        $drawer = $this->drawerMovementsByUser($fromDate, $toDate)[(int) $userId] ?? ['in' => 0.0, 'out' => 0.0, 'adjustment' => 0.0];

        return [
            'transfer_in' => $drawer['in'],
            'transfer_out' => $drawer['out'],
            'cash_to_deposit' => round($cashCollected - $cashRefunded - $cashPaidToDoctors + $drawer['adjustment'] + $drawer['in'] - $drawer['out'], 2),
            'invoice_count' => $invoiceCount,
            'cash_collected' => $cashCollected,
            'non_cash_collected' => round((float) $nonCashCollected, 2),
            'cash_refunded' => $cashRefunded,
            'cash_paid_to_doctors' => $cashPaidToDoctors,
            'net_cash_to_deposit' => round($cashCollected - $cashRefunded - $cashPaidToDoctors, 2),
            'due_amount' => $dueAmount,
        ];
    }

    /**
     * "Category" here is invoice_item_masters.item_name (the Diagnostic Test
     * Category Master -- Pathology, USG, Dental, Doctor Visit, Oxygen
     * Cylinder Rent, etc.), NOT reporting_groups and NOT the coarse
     * INVOICE_TYPE_LABELS map used elsewhere in this file. Same
     * user/date-scoped source rows as buildSummary()/buildLedger() (so the
     * grand total row here reconciles exactly with those), just split by
     * category using the same proportional-weight technique as
     * ItemWiseSummaryReportController -- a multi-line DIAGNOSTIC invoice's
     * amount is divided across its invoice_details.item_code rows by each
     * line's own share of the invoice total; DOCTOR_VISIT invoices carry no
     * invoice_details row at all, so they're attributed wholesale to
     * DOCTOR_VISIT_ITEM_CODE instead.
     */
    public function buildCategoryWiseSummary($userId, string $fromDate, string $toDate): array
    {
        $itemCodeToName = DB::table('invoice_item_masters')->pluck('item_name', 'item_code')->toArray();

        $totals = [];

        /*
        |------------------------------------------------------------------
        | 1) COLLECTIONS -- cash and non-cash, split by category. Scoped by
        |    WHO ACTUALLY COLLECTED the payment and WHEN (daily_transactions
        |    .created_by + transaction_date), not by who raised the invoice
        |    or the invoice's own date -- a due/instalment payment is often
        |    collected by a different staff member, on a different day, than
        |    whoever originally created the invoice. Each transaction's own
        |    amount is split across categories using the invoice's weight
        |    map (the category composition doesn't change between payment
        |    phases, only how much of it -- and in what mode -- has been
        |    collected so far).
        |------------------------------------------------------------------
        */

        $receivedTxns = DB::table('daily_transactions')
            ->where('transaction_type', 'RECEIVED')
            ->where('status', 'ACTIVE')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->get(['invoice_reference', 'received_amount', 'payment_mode', 'transaction_date']);

        // Every refund, regardless of payment_mode -- see buildSummary()'s
        // own comment on $cashRefunded for why.
        $refunds = DB::table('daily_transactions')
            ->where('transaction_type', 'REFUND')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->get(['invoice_reference', 'refund_amount', 'transaction_date']);

        // Both sets of transactions can reference invoices created by, or
        // dated, outside this user/range -- fetch every invoice actually
        // touched so the category weight maps below have what they need.
        $referencedInvoiceNos = $receivedTxns->pluck('invoice_reference')
            ->merge($refunds->pluck('invoice_reference'))
            ->filter()
            ->unique()
            ->values();

        $invoices = DB::table('invoices')
            ->whereIn('invoice_no', $referencedInvoiceNos)
            ->get(['id', 'invoice_no', 'invoice_type', 'item_code']);

        $invoiceByNo = $invoices->keyBy('invoice_no');

        $weightMaps = $this->buildCategoryWeightMaps(
            $invoices->where('invoice_type', '!=', 'DOCTOR_VISIT')->pluck('invoice_no')->values()
        );
        // money received on a replaced invoice also paid for the lines that moved to its replacement
        $receivedWeights = array_replace($weightMaps, ReplacedInvoiceLines::receivedWeights(
            $invoices->where('invoice_type', '!=', 'DOCTOR_VISIT')->pluck('invoice_no'),
            self::UNCATEGORIZED_ITEM
        ));

        // Dental/Eye doctors' visit invoices are reported under Dental/Eye
        // (same rule as the Detail Transaction group breakdown).
        $doctorSpecialisationByInvoice = DB::table('invoices as i')
            ->join('doctors as d', 'd.id', '=', 'i.doctor_id')
            ->where('i.invoice_type', 'DOCTOR_VISIT')
            ->whereIn('i.invoice_no', $referencedInvoiceNos)
            ->pluck('d.specialisation_code', 'i.invoice_no');

        $doctorVisitItemCode = function ($invoiceNo, $date) use (&$doctorSpecialisationByInvoice) {

            if ($date && Carbon::parse($date)->toDateString() >= self::DOCTOR_VISIT_SPECIALISATION_GROUPING_FROM) {
                return self::DOCTOR_VISIT_ITEM_CODE_BY_SPECIALISATION[
                    (int) ($doctorSpecialisationByInvoice[$invoiceNo] ?? 0)
                ] ?? self::DOCTOR_VISIT_ITEM_CODE;
            }

            return self::DOCTOR_VISIT_ITEM_CODE;
        };

        $weightsForInvoice = function ($invoice, $date, $maps) use ($doctorVisitItemCode) {

            if ($invoice->invoice_type === 'DOCTOR_VISIT') {
                return [$doctorVisitItemCode($invoice->invoice_no, $date) => 1.0];
            }

            return $maps[$invoice->invoice_no] ?? [self::UNCATEGORIZED_ITEM => 1.0];
        };

        foreach ($receivedTxns as $txn) {

            $invoice = $invoiceByNo->get($txn->invoice_reference);

            if (!$invoice) {
                continue;
            }

            $column = $txn->payment_mode === 'Cash' ? 'cash_collected' : 'non_cash_collected';

            foreach ($weightsForInvoice($invoice, $txn->transaction_date, $receivedWeights) as $itemCode => $share) {
                $this->addCategoryAmount($totals, $itemCode, $column, (float) $txn->received_amount * $share);
            }
        }

        /*
        |------------------------------------------------------------------
        | 2) CASH REFUNDS processed by this user, split the same way
        |------------------------------------------------------------------
        */

        foreach ($refunds as $refund) {

            $invoice = $invoiceByNo->get($refund->invoice_reference);

            if (!$invoice) {
                $this->addCategoryAmount($totals, self::UNCATEGORIZED_ITEM, 'refund', (float) $refund->refund_amount);
                continue;
            }

            foreach ($weightsForInvoice($invoice, $refund->transaction_date, $weightMaps) as $itemCode => $share) {
                $this->addCategoryAmount($totals, $itemCode, 'refund', (float) $refund->refund_amount * $share);
            }
        }

        /*
        |------------------------------------------------------------------
        | 3) CASH DOCTOR PAYMENTS made by this user -- doctor_settlement_items
        |    already carries its own item_code for every type except
        |    DOCTOR_VISIT (empty item_code there, no line-item exists for a
        |    consultation), so no weight split needed here. The settlement
        |    itself is always physically disbursed in cash by this user
        |    (only ds.payment_mode='CASH' rows draw from their cash drawer
        |    at all -- a BANK/CHEQUE/UPI settlement never touches it and is
        |    correctly excluded here). The split requested is a different
        |    axis: of that cash outflow, how much traces back to an invoice
        |    the PATIENT originally paid in cash vs non-cash
        |    (invoices.payment_mode) -- informational only, both halves
        |    still count as one cash outflow for amount_to_deposit below.
        |------------------------------------------------------------------
        */

        $doctorPayments = DB::table('doctor_settlement_items as dsi')
            ->join('doctor_settlements as ds', 'ds.id', '=', 'dsi.settlement_id')
            ->leftJoin('invoices as inv', 'inv.invoice_no', '=', 'dsi.invoice_no')
            ->where('ds.payment_mode', 'CASH')
            ->where('ds.status', '!=', 'CANCELLED')
            ->where('ds.created_by', $userId)
            ->whereBetween('ds.settlement_date', [$fromDate, $toDate])
            ->select(
                'dsi.item_code',
                'dsi.invoice_type',
                'dsi.invoice_no',
                'dsi.settlement_amount',
                'ds.settlement_date',
                DB::raw("COALESCE(inv.payment_mode, 'Cash') as source_payment_mode")
            )
            ->get();

        // Settlements may reference invoices outside the collection set above.
        $doctorSpecialisationByInvoice = $doctorSpecialisationByInvoice->union(
            DB::table('invoices as i')
                ->join('doctors as d', 'd.id', '=', 'i.doctor_id')
                ->where('i.invoice_type', 'DOCTOR_VISIT')
                ->whereIn('i.invoice_no', $doctorPayments->pluck('invoice_no')->filter()->unique())
                ->pluck('d.specialisation_code', 'i.invoice_no')
        );

        foreach ($doctorPayments as $payment) {

            $itemCode = $payment->invoice_type === 'DOCTOR_VISIT'
                ? $doctorVisitItemCode($payment->invoice_no, $payment->settlement_date)
                : ($payment->item_code ?: self::UNCATEGORIZED_ITEM);

            $column = $payment->source_payment_mode === 'Cash' ? 'doctor_payment_cash_source' : 'doctor_payment_non_cash_source';

            $this->addCategoryAmount($totals, $itemCode, $column, (float) $payment->settlement_amount);
        }

        /*
        |------------------------------------------------------------------
        | ASSEMBLE ROWS -- amount_to_deposit is deliberately cash-only
        |    (cash_collected - refund - doctor_payment, where doctor_payment
        |    is the FULL cash-mode settlement total -- both the cash-source
        |    and non-cash-source halves, since the settlement itself always
        |    leaves this user's cash drawer regardless of how the patient
        |    originally paid), same formula as buildSummary()'s
        |    net_cash_to_deposit -- non-cash collection is shown for
        |    visibility but never enters the deposit figure since it never
        |    physically passes through this user's hands as cash.
        |------------------------------------------------------------------
        */

        // Each column is apportioned to multiples of 10 ACROSS ALL
        // CATEGORIES together (not per-category independently) -- see
        // apportionToNearestTen()'s doc comment for why a mixed-category
        // invoice makes independent per-category rounding both fractional
        // and, worse, liable to not sum back to the real total.
        // NOTE: rounding to 10 was removed -- it made each category (and the
        // grand total) drift from the Detail Transaction view (e.g. Eye
        // 340 vs 338). Exact amounts, same as the Detail group breakdown.
        $exact = fn($col) => array_map(fn($v) => round((float) $v, 2), array_combine(array_keys($totals), array_column($totals, $col)));
        $cashCollectedByItem = $exact('cash_collected');
        $nonCashCollectedByItem = $exact('non_cash_collected');
        $refundByItem = $exact('refund');
        // Doctor payments are exact settlement amounts (never a proportional
        // split of one patient payment), so they must NOT be rounded to 10 --
        // doing so made this summary disagree with the Detail Transaction view.
        $doctorPaymentCashSourceByItem = array_map(fn($v) => round((float) $v, 2), array_combine(array_keys($totals), array_column($totals, 'doctor_payment_cash_source')));
        $doctorPaymentNonCashSourceByItem = array_map(fn($v) => round((float) $v, 2), array_combine(array_keys($totals), array_column($totals, 'doctor_payment_non_cash_source')));

        $rows = collect($totals)
            ->map(function ($cols, $itemCode) use ($itemCodeToName, $cashCollectedByItem, $nonCashCollectedByItem, $refundByItem, $doctorPaymentCashSourceByItem, $doctorPaymentNonCashSourceByItem) {

                $cashCollected = $cashCollectedByItem[$itemCode];
                $nonCashCollected = $nonCashCollectedByItem[$itemCode];
                $refund = $refundByItem[$itemCode];
                $doctorPaymentCashSource = $doctorPaymentCashSourceByItem[$itemCode];
                $doctorPaymentNonCashSource = $doctorPaymentNonCashSourceByItem[$itemCode];
                $doctorPaymentTotal = $doctorPaymentCashSource + $doctorPaymentNonCashSource;

                return [
                    'item_code' => $itemCode,
                    'item_name' => $itemCodeToName[$itemCode] ?? self::UNCATEGORIZED_ITEM,
                    'cash_collected' => $cashCollected,
                    'non_cash_collected' => $nonCashCollected,
                    'total_collected' => $cashCollected + $nonCashCollected,
                    'refund' => $refund,
                    'doctor_payment_cash_source' => $doctorPaymentCashSource,
                    'doctor_payment_non_cash_source' => $doctorPaymentNonCashSource,
                    'amount_to_deposit' => $cashCollected - $refund - $doctorPaymentTotal,
                ];
            })
            ->sortBy('item_name')
            ->values();

        $grandTotal = [
            'cash_collected' => round($rows->sum('cash_collected'), 2),
            'non_cash_collected' => round($rows->sum('non_cash_collected'), 2),
            'total_collected' => round($rows->sum('total_collected'), 2),
            'refund' => round($rows->sum('refund'), 2),
            'doctor_payment_cash_source' => round($rows->sum('doctor_payment_cash_source'), 2),
            'doctor_payment_non_cash_source' => round($rows->sum('doctor_payment_non_cash_source'), 2),
            'amount_to_deposit' => round($rows->sum('amount_to_deposit'), 2),
        ];

        return [
            'rows' => $rows->all(),
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * For each invoice_no, what fraction of its total belongs to each
     * item_code -- derived from each invoice_details line's own share of
     * the invoice's line-item total. Mirrors
     * ItemWiseSummaryReportController::buildInvoiceWeightMaps() exactly
     * (same problem, same DB shape); kept as a separate copy here rather
     * than a shared dependency since the two controllers' surrounding
     * scoping (user+single-day vs global+date-range) differs enough that
     * sharing just this one fragment wasn't worth the indirection.
     */
    private function buildCategoryWeightMaps($invoiceNos): array
    {
        if ($invoiceNos->isEmpty()) {
            return [];
        }

        $detailRows = DB::table('invoice_details')
            ->whereIn('invoice_no', $invoiceNos)
            ->select('invoice_no', 'item_code', DB::raw('SUM(amount) as line_total'))
            ->groupBy('invoice_no', 'item_code')
            ->get();

        $invoiceTotals = [];

        foreach ($detailRows as $d) {
            $invoiceTotals[$d->invoice_no] = ($invoiceTotals[$d->invoice_no] ?? 0) + (float) $d->line_total;
        }

        $weightMaps = [];

        foreach ($detailRows as $d) {

            $total = $invoiceTotals[$d->invoice_no] ?? 0;
            $code = $d->item_code ?: self::UNCATEGORIZED_ITEM;

            $weightMaps[$d->invoice_no][$code] = $total > 0 ? ((float) $d->line_total / $total) : 0;
        }

        return $weightMaps;
    }

    private function addCategoryAmount(array &$totals, string $itemCode, string $column, float $amount): void
    {
        if (!isset($totals[$itemCode])) {
            $totals[$itemCode] = [
                'cash_collected' => 0.0,
                'non_cash_collected' => 0.0,
                'refund' => 0.0,
                'doctor_payment_cash_source' => 0.0,
                'doctor_payment_non_cash_source' => 0.0,
            ];
        }

        $totals[$itemCode][$column] += $amount;
    }

    /**
     * Largest-remainder apportionment: rounds every value in $amountByKey
     * to a multiple of 10 such that they still sum to EXACTLY the true
     * total rounded to the nearest 10 -- the same "amount collected from
     * the patient is always a multiple of 10, with any split across items
     * rounded to the nearest 10 and the remainder absorbed elsewhere"
     * convention used for invoice payment allocation (see
     * DiagnosticInvoiceController::allocatePaymentToInvoiceItems()),
     * applied here because a mixed-category invoice (e.g. one Cardiology +
     * X-Ray invoice paid as a single transaction) splits that one
     * multiple-of-10 payment across categories by each item's share of the
     * invoice total, e.g. 1400/1550 and 150/1550 -- ratios that essentially
     * never divide evenly, so every category's running total ends up
     * fractional (and NOT a multiple of 10) even though every real
     * transaction was.
     *
     * Method: floor() every value down to its own lower multiple of 10,
     * then hand out the shortfall between that and the true total (rounded
     * to the nearest 10) ten rupees at a time to whichever keys had the
     * largest fractional remainder (standard Hamilton/largest-remainder
     * apportionment -- the same method used for e.g. seat allocation --
     * just in units of 10 instead of 1).
     */
    private function apportionToNearestTen(array $amountByKey): array
    {
        $trueTotal = array_sum($amountByKey);
        $targetTotal = (int) (round($trueTotal / 10) * 10);

        $floors = [];
        $remainders = [];

        foreach ($amountByKey as $key => $value) {
            // Epsilon guards against e.g. 19.9999999999 (float imprecision
            // from the division above) flooring to 10 instead of 20.
            $floors[$key] = (int) (floor(($value + 1e-9) / 10) * 10);
            $remainders[$key] = $value - $floors[$key];
        }

        $shortfallUnits = (int) (($targetTotal - array_sum($floors)) / 10);

        arsort($remainders);

        $keysByRemainder = array_keys($remainders);
        $keyCount = count($keysByRemainder);

        for ($i = 0; $i < $shortfallUnits && $keyCount > 0; $i++) {
            $floors[$keysByRemainder[$i % $keyCount]] += 10;
        }

        return $floors;
    }

    /**
     * Full per-transaction ledger plus reporting-group breakdown for one
     * user over a date range. Same formula as buildSummary() above, just
     * itemized -- used for the single-user drill-down view.
     */
    public function buildLedger($userId, string $fromDate, string $toDate): array
    {
        // "Invoices Created" -- see buildSummary()'s matching comment: a
        // distinct metric from the cash figures below (who raised an
        // invoice vs. who is actually holding the cash from it).
        $invoiceCount = DB::table('invoices')
            ->where('created_by', $userId)
            ->whereBetween('invoice_date', [$fromDate, $toDate])
            ->count();

        $ledger = [];

        $cashCollected = 0;
        $cashRefunded = 0;
        $cashPaidToDoctors = 0;

        /*
        |----------------------------------------------------------------
        | 1) COLLECTIONS -- per payment EVENT (daily_transactions), scoped
        |    to WHO ACTUALLY COLLECTED it and WHEN (created_by +
        |    transaction_date), not to who raised the invoice or the
        |    invoice's own date. A due/instalment payment is very often
        |    collected by a different staff member, on a different day,
        |    than whoever originally created the invoice -- scoping by
        |    invoice ownership would silently misattribute that cash to the
        |    wrong person's (or day's) submission. invoices.payment_mode
        |    only holds whichever payment (initial, phase 1, or phase 2)
        |    was recorded LAST, so an invoice paid partly by card and partly
        |    by cash was previously having its ENTIRE total_amount
        |    misclassified into a single bucket based on the last mode used.
        |    Each RECEIVED transaction is its own ledger line here (using
        |    ITS OWN time, which is also more accurate than the invoice's
        |    creation time for a later due-payment phase).
        |----------------------------------------------------------------
        */

        $receivedTxns = DB::table('daily_transactions')
            ->where('transaction_type', 'RECEIVED')
            ->where('status', 'ACTIVE')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->get(['invoice_reference', 'received_amount', 'payment_mode', 'payment_reference', 'created_at', 'patient_name']);

        /*
        |----------------------------------------------------------------
        | 2) REFUNDS processed by this user, same attribution -- every one,
        |    regardless of payment_mode (see buildSummary()'s own comment
        |    on $cashRefunded: a refund is always handed back in cash no
        |    matter how the original payment was collected, so
        |    payment_mode here reflects the ORIGINAL payment, not the
        |    refund itself). payment_mode is still selected/shown on the
        |    slip as that historical context, just no longer filtered on.
        |----------------------------------------------------------------
        */

        $refunds = DB::table('daily_transactions')
            ->where('transaction_type', 'REFUND')
            ->where('created_by', $userId)
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->get(['transaction_no', 'invoice_reference', 'patient_name', 'refund_amount', 'created_at', 'payment_mode']);

        // Both sets of transactions can reference invoices created by, or
        // dated, outside this user/range -- fetch every invoice actually
        // touched (by invoice_no alone) for display fields (type/date/
        // patient name), independent of who raised it or when.
        $referencedInvoiceNos = $receivedTxns->pluck('invoice_reference')
            ->merge($refunds->pluck('invoice_reference'))
            ->filter()
            ->unique()
            ->values();

        $invoiceByNo = DB::table('invoices')
            ->whereIn('invoice_no', $referencedInvoiceNos)
            ->get(['id', 'invoice_no', 'invoice_type', 'invoice_date', 'patient_name'])
            ->keyBy('invoice_no');

        $nonCashCollected = 0;

        foreach ($receivedTxns as $txn) {

            $invoice = $invoiceByNo->get($txn->invoice_reference);

            $amount = round((float) $txn->received_amount, 2);

            if ($txn->payment_mode !== 'Cash') {
                $nonCashCollected += $amount;
            } else {
                $cashCollected += $amount;
            }

            // Non-cash collections are included here too (not just cash) so
            // the ledger's detail rows can be reconciled against BOTH the
            // Cash Collected and Non-Cash Collected summary figures above --
            // previously only cash rows were shown, leaving Non-Cash
            // Collected with no supporting detail on the printed slip.
            $ledger[] = [
                'type' => 'Collection',
                'invoice_no' => $txn->invoice_reference,
                'invoice_type' => $invoice->invoice_type ?? null,
                'category' => $invoice ? (self::INVOICE_TYPE_LABELS[$invoice->invoice_type] ?? $invoice->invoice_type) : '-',
                'transaction_no' => $txn->invoice_reference,
                'transaction_to' => $invoice->patient_name ?? $txn->patient_name,
                'invoice_date' => $invoice->invoice_date ?? null,
                'receive_time' => $txn->created_at,
                'doctor_settlement_time' => null,
                'refund_time' => null,
                'amount' => $amount,
                'payment_mode' => $txn->payment_mode,
                'payment_reference' => $txn->payment_reference,
            ];
        }

        foreach ($refunds as $refund) {

            $invoice = $invoiceByNo->get($refund->invoice_reference);

            $amount = round((float) $refund->refund_amount, 2);

            $cashRefunded += $amount;

            $ledger[] = [
                'type' => 'Refund',
                'invoice_no' => $refund->invoice_reference,
                'invoice_type' => $invoice->invoice_type ?? null,
                'category' => $invoice ? (self::INVOICE_TYPE_LABELS[$invoice->invoice_type] ?? $invoice->invoice_type) : '-',
                'transaction_no' => $refund->transaction_no,
                'transaction_to' => $refund->patient_name,
                'invoice_date' => $invoice->invoice_date ?? null,
                'receive_time' => null,
                'doctor_settlement_time' => null,
                'refund_time' => $refund->created_at,
                'amount' => -$amount,
                'payment_mode' => $refund->payment_mode,
                'payment_reference' => null,
            ];
        }

        /*
        |----------------------------------------------------------------
        | 3) CASH PAYMENTS TO DOCTORS -- settlements MADE BY this user
        |    within the range (doctor_settlements.settlement_date +
        |    created_by), regardless of which date the underlying invoice
        |    was raised on. A referral doctor is often settled in a batch
        |    days after the invoice date, so matching against invoices in
        |    the range would miss (or misdate) these payments; the
        |    settlement's own date is what actually needs to be adjusted
        |    against this range's cash.
        |----------------------------------------------------------------
        */

        $doctorPayments = DB::table('doctor_settlement_items')
            ->join('doctor_settlements', 'doctor_settlements.id', '=', 'doctor_settlement_items.settlement_id')
            ->where('doctor_settlements.payment_mode', 'CASH')
            ->where('doctor_settlements.status', '!=', 'CANCELLED')
            ->where('doctor_settlements.created_by', $userId)
            ->whereBetween('doctor_settlements.settlement_date', [$fromDate, $toDate])
            ->get([
                'doctor_settlement_items.invoice_no',
                'doctor_settlement_items.invoice_type',
                'doctor_settlement_items.settlement_amount',
                'doctor_settlement_items.created_at as item_created_at',
                'doctor_settlements.settlement_no',
                'doctor_settlements.doctor_name',
                'doctor_settlements.payment_mode',
            ]);

        $doctorPaymentInvoiceDates = DB::table('invoices')
            ->whereIn('invoice_no', collect($doctorPayments)->pluck('invoice_no')->unique())
            ->pluck('invoice_date', 'invoice_no');

        $doctorPaymentDetail = [];

        foreach ($doctorPayments as $payment) {

            $invoiceDate = $invoiceByNo->get($payment->invoice_no)?->invoice_date
                ?? $doctorPaymentInvoiceDates[$payment->invoice_no]
                ?? null;

            $amount = round((float) $payment->settlement_amount, 2);

            $cashPaidToDoctors += $amount;

            $ledger[] = [
                'type' => 'Doctor Payment',
                'invoice_no' => $payment->invoice_no,
                'invoice_type' => $payment->invoice_type,
                'category' => self::INVOICE_TYPE_LABELS[$payment->invoice_type] ?? $payment->invoice_type,
                'transaction_no' => $payment->settlement_no,
                'transaction_to' => $payment->doctor_name,
                'invoice_date' => $invoiceDate,
                'receive_time' => null,
                'doctor_settlement_time' => $payment->item_created_at,
                'refund_time' => null,
                'amount' => -$amount,
                'payment_mode' => $payment->payment_mode,
                'payment_reference' => null,
            ];

            $doctorPaymentDetail[] = [
                'invoice_no' => $payment->invoice_no,
                'doctor_name' => $payment->doctor_name,
                'settlement_no' => $payment->settlement_no,
                'settlement_time' => $payment->item_created_at
                    ? Carbon::parse($payment->item_created_at)->format('h:i A')
                    : '-',
                'amount' => $amount,
            ];
        }

        /*
        |----------------------------------------------------------------
        | GROUP-WISE CASH DEPOSIT BREAKDOWN
        | (invoice_details -> reporting_group_items -> reporting_groups)
        |----------------------------------------------------------------
        | $ledger now also carries non-cash Collection rows (for the
        | printed ledger's own detail/reconciliation against Non-Cash
        | Collected -- see the loop above), but this breakdown's Total row
        | is printed directly against net_cash_to_deposit, so it must stay
        | cash-only or it would silently inflate past that figure.
        |
        | Refund rows are always kept: a refund is handed back in cash
        | whatever the ORIGINAL payment_mode was (that mode is only shown as
        | context), and $cashRefunded already deducts it from
        | net_cash_to_deposit. Filtering a refund of a UPI/Card collection
        | out here made the groups sum to more than the printed total.
        */

        $cashOnlyLedger = array_values(array_filter(
            $ledger,
            fn($row) => $row['type'] === 'Refund'
                || strtoupper((string) $row['payment_mode']) === 'CASH'
        ));

        $groupBreakdown = $this->allocateLedgerToReportingGroups($cashOnlyLedger);

        /*
        |----------------------------------------------------------------
        | SORT (chronological, by whichever timestamp is populated)
        |----------------------------------------------------------------
        */

        usort($ledger, function ($a, $b) {

            $timeA = $a['receive_time'] ?? $a['refund_time'] ?? $a['doctor_settlement_time'];
            $timeB = $b['receive_time'] ?? $b['refund_time'] ?? $b['doctor_settlement_time'];

            return strcmp((string) $timeA, (string) $timeB);
        });

        // A doctor-payment or refund row can reference an invoice raised
        // outside this date range (see the settlement-date comment above),
        // so $invoiceByNo alone isn't a complete lookup -- fetch due_amount
        // fresh for every invoice_no actually appearing in the ledger.
        $dueAmountByInvoiceNo = DB::table('invoices')
            ->whereIn('invoice_no', collect($ledger)->pluck('invoice_no')->unique())
            ->pluck('due_amount', 'invoice_no');

        $categoryByInvoiceNo = $this->resolveLedgerCategories($ledger);
        $receivedCategoryByInvoiceNo = $this->receivedCategoriesOfReplacedInvoices($ledger);

        foreach ($ledger as &$row) {

            $time = $row['receive_time'] ?? $row['refund_time'] ?? $row['doctor_settlement_time'];

            $row['invoice_date_fmt'] = $row['invoice_date'] ? Carbon::parse($row['invoice_date'])->format('d-m-Y') : '-';
            $row['time_fmt'] = $time ? Carbon::parse($time)->format('h:i A') : '-';

            // Mirrors ItemWiseReportController::decorateDetailRow()'s
            // payment_status convention -- 'Partial' when the invoice still
            // has a due balance, blank otherwise (fully paid invoices don't
            // need a status called out on the deposit slip).
            $dueAmount = (float) ($dueAmountByInvoiceNo[$row['invoice_no']] ?? 0);
            $row['payment_status'] = $dueAmount > 0 ? 'Partial' : '';

            // Real invoice_item_masters.item_name (e.g. "Pathology", "USG",
            // "Doctor Visit") instead of the coarser INVOICE_TYPE_LABELS
            // value each row started with -- matches what "Category Wise
            // Summary" already shows elsewhere on this same dashboard.
            if (isset($categoryByInvoiceNo[$row['invoice_no']])) {
                $row['category'] = $categoryByInvoiceNo[$row['invoice_no']];
            }

            if ($row['type'] === 'Collection' && isset($receivedCategoryByInvoiceNo[$row['invoice_no']])) {
                $row['category'] = $receivedCategoryByInvoiceNo[$row['invoice_no']];
            }
        }
        unset($row);

        $cashCollected = round($cashCollected, 2);
        $cashRefunded = round($cashRefunded, 2);
        $cashPaidToDoctors = round($cashPaidToDoctors, 2);

        $doctorPayable = $this->doctorPayableCreatedBy($userId, $fromDate, $toDate);

        // Approved Admin adjustments (cash handed back by accounts to clear
        // a deficit) dated within the range -- added to the day's position,
        // listed on the slip, and NOT part of the ledger above so they never
        // reach the reporting-group allocation or any revenue figure.
        $adjustments = DB::table('cash_adjustments')
            ->where('user_id', $userId)
            ->where('status', 'ACTIVE')
            ->whereBetween('adjustment_date', [$fromDate, $toDate])
            ->orderBy('id')
            ->get(['adjustment_no', 'adjustment_date', 'amount', 'source', 'reference_date', 'reference_note', 'remarks', 'created_by_name'])
            ->map(fn($a) => [
                'adjustment_no' => $a->adjustment_no,
                'adjustment_date' => $a->adjustment_date,
                'amount' => round((float) $a->amount, 2),
                'source' => $a->source,
                'reference_date' => $a->reference_date,
                'reference_note' => $a->reference_note,
                'remarks' => $a->remarks,
                'approved_by' => $a->created_by_name,
            ])
            ->all();

        $adjustmentTotal = round(array_sum(array_column($adjustments, 'amount')), 2);

        // Cash taken from / given to colleagues. Like adjustments, it moves
        // the day's position but is not part of the ledger or any revenue.
        $transfers = $this->transfersFor((int) $userId, $fromDate, $toDate);
        $transferIn = $transfers['in'];
        $transferOut = $transfers['out'];

        // Deficits from EARLIER days still unresolved (0 or negative).
        // Information only -- never reduces this day's deposit.
        $pendingPriorDeficit = app(CashInHandService::class)->pendingDeficitBefore((int) $userId, $fromDate);

        $netCash = round($cashCollected - $cashRefunded - $cashPaidToDoctors, 2);

        return [
            'ledger' => $ledger,
            'doctor_payments' => $doctorPaymentDetail,
            'group_breakdown' => $groupBreakdown,
            'summary' => [
                'invoice_count' => $invoiceCount,
                'cash_collected' => $cashCollected,
                'non_cash_collected' => round((float) $nonCashCollected, 2),
                'cash_refunded' => $cashRefunded,
                'doctor_payable' => $doctorPayable,
                'cash_paid_to_doctors' => $cashPaidToDoctors,
                'net_cash_to_deposit' => $netCash,
                'adjustment_total' => $adjustmentTotal,
                'pending_prior_deficit' => $pendingPriorDeficit,
                'transfer_in' => $transferIn,
                'transfer_out' => $transferOut,
                'closing_position' => round($netCash + $adjustmentTotal + $transferIn - $transferOut, 2),
            ],
            'adjustments' => $adjustments,
            'transfers' => $transfers['rows'],
        ];
    }

    /**
     * What moved each user's drawer in the range besides trading: cash taken
     * from / given to colleagues and approved Admin adjustments. Net cash +
     * adjustment + in - out is what the daily slip says to deposit.
     *
     * @return array<int,array{in:float,out:float,adjustment:float}>
     */
    public function drawerMovementsByUser(string $fromDate, string $toDate): array
    {
        $out = [];

        $add = function ($userId, string $key, $amount) use (&$out) {
            $out[(int) $userId] ??= ['in' => 0.0, 'out' => 0.0, 'adjustment' => 0.0];
            $out[(int) $userId][$key] = round($out[(int) $userId][$key] + (float) $amount, 2);
        };

        $transfers = DB::table('cash_transfers')
            ->where('status', 'ACCEPTED')
            ->whereBetween('transfer_date', [$fromDate, $toDate])
            ->get(['from_user_id', 'to_user_id', 'amount']);

        foreach ($transfers as $t) {
            $add($t->to_user_id, 'in', $t->amount);
            $add($t->from_user_id, 'out', $t->amount);
        }

        $adjustments = DB::table('cash_adjustments')
            ->where('status', 'ACTIVE')
            ->whereBetween('adjustment_date', [$fromDate, $toDate])
            ->get(['user_id', 'amount']);

        foreach ($adjustments as $a) {
            $add($a->user_id, 'adjustment', $a->amount);
        }

        return $out;
    }

    /**
     * Accepted cash transfers of one user in the range.
     *
     * @return array{rows:array,in:float,out:float}
     */
    public function transfersFor(int $userId, string $fromDate, string $toDate): array
    {
        $names = DB::table('users')->pluck('name', 'id');

        $rows = DB::table('cash_transfers')
            ->where('status', 'ACCEPTED')
            ->whereBetween('transfer_date', [$fromDate, $toDate])
            ->where(fn($q) => $q->where('from_user_id', $userId)->orWhere('to_user_id', $userId))
            ->orderBy('id')
            ->get()
            ->map(function ($t) use ($userId, $names) {
                $received = (int) $t->to_user_id === $userId;

                return [
                    'transfer_no' => $t->transfer_no,
                    'direction' => $received ? 'Received from colleague' : 'Given to colleague',
                    'colleague' => $names[$received ? $t->from_user_id : $t->to_user_id] ?? '-',
                    'amount' => round(($received ? 1 : -1) * (float) $t->amount, 2),
                    'time_fmt' => $t->responded_at ? Carbon::parse($t->responded_at)->format('h:i A') : '-',
                    'note' => $t->note,
                ];
            });

        return [
            'rows' => $rows->all(),
            'in' => round((float) $rows->where('amount', '>', 0)->sum('amount'), 2),
            'out' => round(abs((float) $rows->where('amount', '<', 0)->sum('amount')), 2),
        ];
    }

    /**
     * Doctor payable that fell due on the invoices this user billed in the range --
     * the same figure as the Reporting Group Summary's "Doctor Payable" column.
     * Payables of cancelled invoices that were never paid out are left out (the
     * doctor's share of a cancelled invoice is never paid).
     */
    private function doctorPayableCreatedBy($userId, string $fromDate, string $toDate): float
    {
        $sum = DB::table('doctor_payables as dp')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'dp.invoice_id')
            ->where('dp.payment_status', '!=', 'CANCELLED')
            ->where(function ($q) {
                $q->whereNull('inv.cancelled')
                    ->orWhere('inv.cancelled', '!=', 'Y')
                    ->orWhere('dp.payment_status', 'PAID');
            })
            ->where('dp.created_by', $userId)
            ->whereBetween(DB::raw('DATE(dp.created_at)'), [$fromDate, $toDate])
            ->sum('dp.payable_amount');

        return round((float) $sum, 2);
    }

    /**
     * Allocate every signed ledger amount (collection +, refund/doctor payment -)
     * across reporting groups, using invoice_details.item_code as the link.
     * An invoice with multiple line items splits its amount proportionally
     * by each line's amount. Items with no reporting group land in an
     * "Unassigned" bucket so the breakdown always reconciles to the total.
     */
    private function allocateLedgerToReportingGroups(array $ledger): array
    {
        $invoiceNos = collect($ledger)->pluck('invoice_no')->unique()->values();

        $detailsByInvoice = DB::table('invoice_details')
            ->whereIn('invoice_no', $invoiceNos)
            ->get(['invoice_no', 'item_code', 'item_description', 'amount'])
            ->groupBy('invoice_no');

        $receivedByInvoice = ReplacedInvoiceLines::received($invoiceNos);

        $itemToGroupId = DB::table('reporting_group_items')->pluck('reporting_group_id', 'item_code');

        $groupNames = DB::table('reporting_groups')->pluck('group_name', 'id');

        // Doctor-visit invoices of a Dental/Eye doctor are reported under
        // that Dental/Eye group (with its diagnostic tests), not under the
        // generic Doctor Visit group.
        $doctorSpecialisationByInvoice = DB::table('invoices as i')
            ->join('doctors as d', 'd.id', '=', 'i.doctor_id')
            ->where('i.invoice_type', 'DOCTOR_VISIT')
            ->whereIn('i.invoice_no', $invoiceNos)
            ->pluck('d.specialisation_code', 'i.invoice_no');

        $totals = [];

        // Tracks which specific items/invoices actually fell into the
        // Unassigned bucket, keyed to dedupe, so the UI can tell someone
        // exactly what to map into a reporting group instead of just
        // showing an unexplained leftover total.
        $unassignedItems = [];

        foreach ($ledger as $row) {

            $amount = (float) $row['amount'];

            $items = ($row['type'] === 'Collection' ? $receivedByInvoice->get($row['invoice_no']) : null)
                ?? $detailsByInvoice->get($row['invoice_no'], collect());

            $totalLineAmount = $items->sum('amount');

            if ($items->isEmpty() || $totalLineAmount <= 0) {

                $fallbackCode = self::FALLBACK_ITEM_CODE_BY_INVOICE_TYPE[$row['invoice_type'] ?? null] ?? null;

                $rowTime = $row['receive_time'] ?? $row['refund_time'] ?? $row['doctor_settlement_time'] ?? null;

                if (($row['invoice_type'] ?? null) === 'DOCTOR_VISIT'
                    && $rowTime
                    && Carbon::parse($rowTime)->toDateString() >= self::DOCTOR_VISIT_SPECIALISATION_GROUPING_FROM) {
                    $fallbackCode = self::DOCTOR_VISIT_ITEM_CODE_BY_SPECIALISATION[
                        (int) ($doctorSpecialisationByInvoice[$row['invoice_no']] ?? 0)
                    ] ?? $fallbackCode;
                }

                $groupId = $fallbackCode ? ($itemToGroupId[$fallbackCode] ?? null) : null;

                if ($groupId) {

                    $label = $groupNames[$groupId] ?? self::UNASSIGNED_GROUP_LABEL;

                    $totals[$label] = ($totals[$label] ?? 0) + $amount;

                    continue;
                }

                $totals[self::UNASSIGNED_GROUP_LABEL] = ($totals[self::UNASSIGNED_GROUP_LABEL] ?? 0) + $amount;

                $key = 'no-billing-detail:' . $row['invoice_no'];
                $unassignedItems[$key] = [
                    'item_code' => null,
                    'item_description' => '(No billing line items found on this invoice)',
                    'invoice_no' => $row['invoice_no'],
                ];

                continue;
            }

            foreach ($items as $item) {

                $share = $amount * ((float) $item->amount / $totalLineAmount);

                $groupId = $itemToGroupId[$item->item_code] ?? null;

                $label = $groupId ? ($groupNames[$groupId] ?? self::UNASSIGNED_GROUP_LABEL) : self::UNASSIGNED_GROUP_LABEL;

                $totals[$label] = ($totals[$label] ?? 0) + $share;

                if ($label === self::UNASSIGNED_GROUP_LABEL) {

                    $key = $item->item_code . '|' . $row['invoice_no'];
                    $unassignedItems[$key] = [
                        'item_code' => $item->item_code,
                        'item_description' => $item->item_description,
                        'invoice_no' => $row['invoice_no'],
                    ];
                }
            }
        }

        $breakdown = collect($totals)
            ->map(fn($amount, $label) => [
                'group_name' => $label,
                'amount' => round($amount, 2),
                'items' => $label === self::UNASSIGNED_GROUP_LABEL
                    ? array_values($unassignedItems)
                    : [],
            ])
            ->values()
            ->sortBy('group_name')
            ->values()
            ->all();

        return $breakdown;
    }

    /**
     * Category label for the collection rows of replaced invoices: every
     * category the money paid for, not only the cancelled ones.
     *
     * @return array<string,string> [invoice_no => item_name list]
     */
    private function receivedCategoriesOfReplacedInvoices(array $ledger): array
    {
        $itemCodeToName = DB::table('invoice_item_masters')->pluck('item_name', 'item_code');

        return ReplacedInvoiceLines::received(collect($ledger)->pluck('invoice_no'))
            ->map(fn($lines) => $lines->pluck('item_code')
                ->map(fn($code) => $itemCodeToName[$code] ?? null)
                ->filter()
                ->unique()
                ->implode(', '))
            ->filter()
            ->all();
    }

    /**
     * invoice_item_masters.item_name per invoice_no appearing in the
     * ledger -- e.g. "Pathology", "USG", "Doctor Visit" -- for display in
     * the ledger's Category column. DIAGNOSTIC invoices are resolved from
     * their real invoice_details.item_code line items (comma-joined when
     * one invoice mixes categories, e.g. Pathology + X-Ray); every other
     * invoice type has no invoice_details row at all, so it's resolved via
     * FALLBACK_ITEM_CODE_BY_INVOICE_TYPE instead -- the same fixed
     * item_code buildCategoryWiseSummary() already uses for those types.
     *
     * @return array<string,string> [invoice_no => item_name]
     */
    private function resolveLedgerCategories(array $ledger): array
    {
        $invoiceTypeByNo = collect($ledger)->pluck('invoice_type', 'invoice_no');

        $itemCodeToName = DB::table('invoice_item_masters')->pluck('item_name', 'item_code');

        $categories = [];

        foreach ($invoiceTypeByNo as $invoiceNo => $invoiceType) {

            $fallbackCode = self::FALLBACK_ITEM_CODE_BY_INVOICE_TYPE[$invoiceType] ?? null;

            if ($fallbackCode) {
                $categories[$invoiceNo] = $itemCodeToName[$fallbackCode] ?? $invoiceType;
            }
        }

        $diagnosticInvoiceNos = collect($invoiceTypeByNo)
            ->filter(fn($type) => $type === 'DIAGNOSTIC')
            ->keys();

        if ($diagnosticInvoiceNos->isNotEmpty()) {

            $detailRows = DB::table('invoice_details')
                ->whereIn('invoice_no', $diagnosticInvoiceNos)
                ->select('invoice_no', 'item_code')
                ->distinct()
                ->get();

            foreach ($detailRows->groupBy('invoice_no') as $invoiceNo => $rows) {

                $names = $rows->pluck('item_code')
                    ->map(fn($code) => $itemCodeToName[$code] ?? null)
                    ->filter()
                    ->unique()
                    ->values();

                if ($names->isNotEmpty()) {
                    $categories[$invoiceNo] = $names->implode(', ');
                }
            }
        }

        return $categories;
    }
}
