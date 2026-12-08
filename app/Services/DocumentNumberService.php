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

        $seq = (int) $row->last_value + 1;

        DB::table('document_sequences')
            ->where('id', $row->id)
            ->update(['last_value' => $seq, 'updated_at' => now()]);

        return [$series . '-' . str_pad((string) $seq, (int) $row->pad_length, '0', STR_PAD_LEFT), $seq];
    }
}
