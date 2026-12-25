<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which lines the money RECEIVED on a replaced (partially cancelled) invoice paid for.
 *
 * A partial cancellation moves the kept lines to a new invoice number and leaves only
 * the cancelled lines on the old one -- but the money originally collected stays
 * recorded against the old number. Splitting that receipt by the old invoice's lines
 * alone would credit all of it to the cancelled categories. It has to be split over
 * the cancelled lines AND the lines that moved, following the chain when the
 * replacement was itself replaced.
 *
 * Refunds need no adjustment: they pay back the cancelled lines, which are exactly
 * the lines still on the old invoice. Money collected on a replacement invoice is
 * likewise split by that invoice's own lines.
 */
class ReplacedInvoiceLines
{
    /**
     * Lines for the replaced invoices among $invoiceNos; other invoices are absent.
     *
     * @return Collection<string, Collection> [invoice_no => lines (item_code, item_description, amount)]
     */
    public static function received(iterable $invoiceNos): Collection
    {
        $invoiceNos = collect($invoiceNos)->filter()->unique()->values();
        $chains = [];
        $frontier = [];

        foreach ($invoiceNos as $invoiceNo) {
            $chains[$invoiceNo] = [$invoiceNo => true];
            $frontier[$invoiceNo] = [$invoiceNo];
        }

        while ($frontier) {
            $current = collect($frontier)->flatten()->unique()->values();
            $replacements = [];

            foreach ($current->chunk(1000) as $chunk) {
                DB::table('invoice_partial_cancellations')
                    ->whereIn('original_invoice_no', $chunk->all())
                    ->whereNotNull('new_invoice_no')
                    ->select('original_invoice_no', 'new_invoice_no')
                    ->distinct()
                    ->get()
                    ->each(function ($r) use (&$replacements) {
                        $replacements[$r->original_invoice_no][] = $r->new_invoice_no;
                    });
            }

            $next = [];

            foreach ($frontier as $root => $members) {
                foreach ($members as $member) {
                    foreach ($replacements[$member] ?? [] as $new) {
                        if (!isset($chains[$root][$new])) {
                            $chains[$root][$new] = true;
                            $next[$root][] = $new;
                        }
                    }
                }
            }

            $frontier = $next;
        }

        $chains = array_filter($chains, fn ($members) => count($members) > 1);

        if (!$chains) {
            return collect();
        }

        $all = collect($chains)->flatMap(fn ($members) => array_keys($members))->unique()->values();
        $lines = collect();

        foreach ($all->chunk(1000) as $chunk) {
            $lines = $lines->concat(
                DB::table('invoice_details')
                    ->whereIn('invoice_no', $chunk->all())
                    ->get(['invoice_no', 'item_code', 'item_description', 'amount'])
            );
        }

        $byInvoice = $lines->groupBy('invoice_no');

        return collect($chains)->map(
            fn ($members) => collect(array_keys($members))->flatMap(fn ($no) => $byInvoice->get($no, collect()))->values()
        );
    }

    /**
     * The same lines as item-code shares, for overriding a report's weight map when
     * splitting RECEIVED amounts.
     *
     * @return array<string, array<string, float>> [invoice_no => [item_code => share]]
     */
    public static function receivedWeights(iterable $invoiceNos, string $blankCode = ''): array
    {
        $weights = [];

        foreach (self::received($invoiceNos) as $invoiceNo => $lines) {
            $total = (float) $lines->sum('amount');

            if ($total <= 0) {
                continue;
            }

            foreach ($lines as $line) {
                $code = $line->item_code ?: $blankCode;
                $weights[$invoiceNo][$code] = ($weights[$invoiceNo][$code] ?? 0) + (float) $line->amount / $total;
            }
        }

        return $weights;
    }
}
