<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The one place that gives orders their accounting number (orders.num).
 *
 * Each prefix counts on its own (document_sequences). The counter row is locked
 * and the order is created in the same transaction, so two orders saved at the
 * same moment never share a number, and a failed save does not use one up.
 * When the caller already has a transaction open, the lock is held until that
 * outer transaction commits.
 *
 * Where one transaction creates two orders, take IN before OUT (contract opening
 * and re-provide do), so two such transactions can never deadlock.
 */
class DocumentNumberService
{
    /** in → IN / T-IN; out, cost_out and any other outgoing type → OUT / T-OUT. */
    public static function seriesFor(string $type, bool $cash): string
    {
        $direction = $type === 'in' ? 'IN' : 'OUT';

        return $cash ? $direction : 'T-' . $direction;
    }

    /**
     * Creates the order with the next number of its series. Any num, num_series or
     * num_seq passed in is replaced.
     */
    public function createOrder(array $attributes): Order
    {
        $series = self::seriesFor((string) $attributes['type'], (bool) ($attributes['cash'] ?? false));

        return DB::transaction(function () use ($attributes, $series) {
            [$num, $seq] = $this->next($series);

            return Order::create(array_merge($attributes, [
                'num'        => $num,
                'num_series' => $series,
                'num_seq'    => $seq,
            ]));
        });
    }

    /**
     * Creates an order dated in the past at its place in the series: right after the
     * last order of its date (or earlier). Every later order in the series moves up by
     * one, so numbers stay in date order. An order for today takes the next number as
     * createOrder() does whenever nothing is dated after it.
     */
    public function createOrderAtDate(array $attributes): Order
    {
        $series = self::seriesFor((string) $attributes['type'], (bool) ($attributes['cash'] ?? false));
        $date = substr((string) $attributes['date'], 0, 10);

        return DB::transaction(function () use ($attributes, $series, $date) {
            $sequence = $this->lockSeries([$series])[$series];
            $seq = $this->openSlot($series, $date, $sequence);

            return Order::create(array_merge($attributes, [
                'num'        => $this->format($series, $seq, $sequence),
                'num_series' => $series,
                'num_seq'    => $seq,
            ]));
        });
    }

    /**
     * An order whose date or cash/bank side was edited: takes it out of its place (the
     * later orders of the old series move down by one) and puts it in at its new date
     * in the series for its side (the later orders there move up by one).
     *
     * Orders numbered before the per-series counters (num_seq NULL) keep their number;
     * only their date and cash change.
     */
    public function placeOrder(Order $order, string $date, bool $cash): Order
    {
        $date = substr($date, 0, 10);
        $newSeries = self::seriesFor((string) $order->type, $cash);
        $oldSeries = $order->num_series;
        $oldSeq = $order->num_seq;
        $sameDate = substr((string) $order->date, 0, 10) === $date;

        if ($oldSeq === null || $oldSeries === null) {
            $order->fill(['date' => $date, 'cash' => $cash])->save();

            return $order;
        }

        if ($sameDate && $oldSeries === $newSeries) {
            if ((bool) $order->cash !== $cash) {
                $order->fill(['cash' => $cash])->save();
            }

            return $order;
        }

        return DB::transaction(function () use ($order, $date, $cash, $newSeries, $oldSeries, $oldSeq) {
            $sequences = $this->lockSeries(array_unique([$oldSeries, $newSeries]));

            // Out of the old place: free the slot, then close the gap.
            Order::withTrashed()->whereKey($order->id)->update(['num_seq' => null]);
            // Keep the model in step with the row, so the save below always writes num_seq
            // back (an order that lands on the same sequence value would otherwise stay NULL).
            $order->num_seq = null;
            $order->syncOriginalAttribute('num_seq');
            Order::withTrashed()
                ->where('num_series', $oldSeries)
                ->where('num_seq', '>', $oldSeq)
                ->orderBy('num_seq')
                ->update([
                    // num first: MySQL applies SET left to right, so it must read the old num_seq.
                    'num'     => $this->numExpression($oldSeries, -1, $sequences[$oldSeries]),
                    'num_seq' => DB::raw('num_seq - 1'),
                ]);
            DB::table('document_sequences')->where('series', $oldSeries)
                ->update(['last_value' => DB::raw('`last_value` - 1'), 'updated_at' => now()]);
            $sequences[$oldSeries]->last_value--;

            $seq = $this->openSlot($newSeries, $date, $sequences[$newSeries], $order->id);

            $order->fill([
                'date'       => $date,
                'cash'       => $cash,
                'num'        => $this->format($newSeries, $seq, $sequences[$newSeries]),
                'num_series' => $newSeries,
                'num_seq'    => $seq,
            ])->save();

            return $order;
        });
    }

    /**
     * Makes room for one order dated $date in $series and returns its sequence value:
     * one past the highest number dated on or before $date (soft-deleted orders count,
     * they keep their number). Later orders move up by one; the counter goes up by one.
     */
    private function openSlot(string $series, string $date, object $sequence, ?int $exceptOrderId = null): int
    {
        $numbered = Order::withTrashed()
            ->where('num_series', $series)
            ->whereNotNull('num_seq')
            ->when($exceptOrderId, fn ($q) => $q->whereKeyNot($exceptOrderId));

        $before = (clone $numbered)->whereDate('date', '<=', $date)->max('num_seq');
        $seq = $before !== null
            ? (int) $before + 1
            : (int) ((clone $numbered)->min('num_seq') ?? ((int) $sequence->last_value + 1));

        // Last in the series: take the counter's next number, so a counter set to a new
        // start (T-OUT 455 while the last order is 452) is followed as createOrder() does.
        if (!(clone $numbered)->where('num_seq', '>=', $seq)->exists()) {
            $seq = max($seq, (int) $sequence->last_value + 1);
        }

        // Move the later orders up, highest first so the unique index never clashes.
        (clone $numbered)
            ->where('num_seq', '>=', $seq)
            ->orderByDesc('num_seq')
            ->update([
                // num first: MySQL applies SET left to right, so it must read the old num_seq.
                'num'     => $this->numExpression($series, 1, $sequence),
                'num_seq' => DB::raw('num_seq + 1'),
            ]);

        // The counter goes up by one, and never stays below a number already issued.
        $last = max(
            (int) $sequence->last_value + 1,
            $seq,
            (int) (clone $numbered)->max('num_seq')
        );
        DB::table('document_sequences')->where('series', $series)
            ->update(['last_value' => $last, 'updated_at' => now()]);
        $sequence->last_value = $last;

        return $seq;
    }

    /** Locks the counter rows, in name order so two edits never deadlock. */
    private function lockSeries(array $series): array
    {
        sort($series);
        $rows = [];
        foreach ($series as $name) {
            $row = DB::table('document_sequences')->where('series', $name)->lockForUpdate()->first();
            if (!$row) {
                throw new RuntimeException("Order number series {$name} is not set up (document_sequences).");
            }
            $rows[$name] = $row;
        }

        return $rows;
    }

    private function format(string $series, int $seq, object $sequence): string
    {
        return $series . '-' . str_pad((string) $seq, (int) $sequence->pad_length, '0', STR_PAD_LEFT);
    }

    /** SQL for the printed number after num_seq moves by $delta (same format as format()). */
    private function numExpression(string $series, int $delta, object $sequence)
    {
        $value = sprintf('(num_seq %s %d)', $delta < 0 ? '-' : '+', abs($delta));

        // GREATEST: like str_pad, never cut a number longer than the pad length.
        return DB::raw(sprintf(
            "CONCAT(%s, '-', LPAD(%s, GREATEST(%d, CHAR_LENGTH(%s)), '0'))",
            DB::getPdo()->quote($series),
            $value,
            (int) $sequence->pad_length,
            $value
        ));
    }

    /**
     * Takes the next number of a series. Must run inside a transaction that also
     * saves the document, or the number is used up even if the save fails.
     *
     * @return array{0: string, 1: int} the printed number (T-OUT-00444) and the sequence value
     */
    private function next(string $series): array
    {
        $row = DB::table('document_sequences')
            ->where('series', $series)
            ->lockForUpdate()
            ->first();

        if (!$row) {
            throw new RuntimeException("Order number series {$series} is not set up (document_sequences).");
        }

        // Never reuse a number already issued, even if the counter was set below it.
        $issued = (int) Order::withTrashed()->where('num_series', $series)->max('num_seq');
        $seq = max((int) $row->last_value, $issued) + 1;

        DB::table('document_sequences')
            ->where('id', $row->id)
            ->update(['last_value' => $seq, 'updated_at' => now()]);

        return [$series . '-' . str_pad((string) $seq, (int) $row->pad_length, '0', STR_PAD_LEFT), $seq];
    }
}
