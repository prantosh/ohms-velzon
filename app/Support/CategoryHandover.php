<?php

namespace App\Support;

use App\Services\CashLedgerService;
use Illuminate\Support\Facades\DB;

/**
 * The cash a user physically hands to each category's accountant for one day, so
 * that the category figures add up to the cash actually deposited.
 *
 * 1. Cash given to a colleague comes out of the categories the colleague is short
 *    in; anything left is shared across the lender's other categories.
 * 2. A category that paid out more cash than it took in is then covered by the
 *    user's other categories, in proportion to their cash (the same rule as the
 *    monthly statement's bank adjustment).
 */
class CategoryHandover
{
    public function __construct(private CashLedgerService $ledger)
    {
    }

    /**
     * @return array{rows: array<int,array{item_name:string,position:float,transfer:float,cover:float,handover:float}>,
     *               totals: array{position:float,transfer:float,cover:float,handover:float}}|null
     *               null when every category is handed over exactly as collected
     */
    public function build(int $userId, string $date, array $summaryRows): ?array
    {
        $names = [];
        $start = [$userId => $this->positions($summaryRows, $names)];
        $now = $start;
        $allocations = [];

        // every transfer of the day, in order: a colleague's own earlier transfers
        // change what they are still short of
        $transfers = DB::table('cash_transfers')
            ->where('status', 'ACCEPTED')
            ->whereDate('transfer_date', $date)
            ->orderBy('id')
            ->get(['id', 'from_user_id', 'to_user_id', 'amount', 'return_of_id']);

        foreach ($transfers as $t) {
            $from = (int) $t->from_user_id;
            $to = (int) $t->to_user_id;

            foreach ([$from, $to] as $id) {
                if (!isset($now[$id])) {
                    $start[$id] = $now[$id] = $this->positions(
                        $this->ledger->buildCategoryWiseSummary($id, $date, $date)['rows'],
                        $names
                    );
                }
            }

            $allocation = $this->allocate((float) $t->amount, $now[$from], $now[$to], $allocations[$t->return_of_id] ?? null);
            $allocations[$t->id] = $allocation;

            foreach ($allocation as $code => $amount) {
                $now[$from][$code] = ($now[$from][$code] ?? 0) - $amount;
                $now[$to][$code] = ($now[$to][$code] ?? 0) + $amount;
            }
        }

        $mine = $now[$userId];
        $cover = [];
        $short = array_map(fn ($v) => -$v, array_filter($mine, fn ($v) => $v < -0.004));
        $spare = array_filter($mine, fn ($v) => $v > 0.004);
        $moved = min(array_sum($short), array_sum($spare));

        if ($moved > 0) {
            foreach ($this->split($moved, $short) as $code => $amount) {
                $cover[$code] = $amount;
            }
            foreach ($this->split($moved, $spare) as $code => $amount) {
                $cover[$code] = -$amount;
            }
        }

        $rows = [];

        foreach (array_keys($mine) as $code) {
            $position = $start[$userId][$code] ?? 0.0;
            $transfer = round($mine[$code] - $position, 2);
            $covered = round($cover[$code] ?? 0, 2);

            $rows[] = [
                'item_name' => $names[$code] ?? $code,
                'position' => round($position, 2),
                'transfer' => $transfer,
                'cover' => $covered,
                'handover' => round($mine[$code] + $covered, 2),
            ];
        }

        if (!array_filter($rows, fn ($r) => abs($r['transfer']) > 0.004 || abs($r['cover']) > 0.004)) {
            return null;
        }

        usort($rows, fn ($a, $b) => strcmp($a['item_name'], $b['item_name']));

        $totals = [];
        foreach (['position', 'transfer', 'cover', 'handover'] as $column) {
            $totals[$column] = round(array_sum(array_column($rows, $column)), 2);
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    private function positions(array $summaryRows, array &$names): array
    {
        $positions = [];

        foreach ($summaryRows as $row) {
            $names[$row['item_code']] = $row['item_name'];
            $positions[$row['item_code']] = (float) $row['amount_to_deposit'];
        }

        return $positions;
    }

    /** Which categories the transferred cash belongs to. */
    private function allocate(float $amount, array $lender, array $borrower, ?array $returnOf): array
    {
        // cash handed back goes back to the categories it was lent from
        if ($returnOf) {
            return $this->split($amount, $returnOf);
        }

        $spare = array_filter($lender, fn ($v) => $v > 0.004);

        $needed = [];
        foreach ($spare as $code => $cash) {
            if (($borrower[$code] ?? 0) < -0.004) {
                $needed[$code] = min($cash, -$borrower[$code]);
            }
        }

        $allocation = $this->split(min($amount, array_sum($needed)), $needed);

        $rest = $amount - array_sum($allocation);

        if ($rest > 0.004) {
            foreach ($allocation as $code => $taken) {
                $spare[$code] -= $taken;
            }
            $spare = array_filter($spare, fn ($v) => $v > 0.004);

            foreach ($this->split(min($rest, array_sum($spare)), $spare) as $code => $share) {
                $allocation[$code] = ($allocation[$code] ?? 0) + $share;
            }
        }

        return $allocation;
    }

    /** Shares $total in proportion to $weights in whole rupees that add up exactly. */
    private function split(float $total, array $weights): array
    {
        $sum = array_sum($weights);

        if ($total <= 0 || $sum <= 0) {
            return [];
        }

        $exact = array_map(fn ($w) => $total * $w / $sum, $weights);
        $shares = array_map(fn ($v) => floor($v + 0.000001), $exact);
        $left = $total - array_sum($shares);

        $fractions = [];
        foreach ($exact as $code => $value) {
            $fractions[$code] = $value - $shares[$code];
        }
        arsort($fractions);

        foreach (array_keys($fractions) as $code) {
            if ($left <= 0.000001) {
                break;
            }
            $add = min(1, $left);
            $shares[$code] += $add;
            $left -= $add;
        }

        return $shares;
    }
}
