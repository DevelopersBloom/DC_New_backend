<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Separate order numbering per prefix (IN, OUT, T-IN, T-OUT).
 *
 *  - document_sequences:      one counter row per series; last_value is the last number
 *                             issued. App\Services\DocumentNumberService locks the row
 *                             (SELECT … FOR UPDATE) and creates the order in the same
 *                             transaction, so numbers are never shared and never skipped.
 *  - orders.num_series/seq:   the series and number of orders issued from a counter.
 *                             Older orders keep NULL there, so their (sometimes repeated)
 *                             numbers do not clash with the unique index; num stays the
 *                             printed text (T-OUT-00444).
 *
 * Start values come from config/orders.php (env ORDER_NUM_START_*). A counter that
 * already exists is never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('series', 10)->unique();         // IN, OUT, T-IN, T-OUT
            $table->unsignedInteger('last_value');          // last number issued
            $table->unsignedTinyInteger('pad_length')->default(5);
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('num_series', 10)->nullable()->after('num');
            $table->unsignedInteger('num_seq')->nullable()->after('num_series');

            $table->unique(['num_series', 'num_seq'], 'orders_num_series_seq_unique');
        });

        $now = now();
        $padLength = (int) config('orders.numbering.pad_length', 5);

        DB::table('document_sequences')->insertOrIgnore(
            collect(config('orders.numbering.start'))
                ->map(fn (int $start, string $series) => [
                    'series'     => $series,
                    'last_value' => max($start - 1, 0),
                    'pad_length' => $padLength,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all()
        );
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_num_series_seq_unique');
            $table->dropColumn(['num_series', 'num_seq']);
        });

        Schema::dropIfExists('document_sequences');
    }
};
