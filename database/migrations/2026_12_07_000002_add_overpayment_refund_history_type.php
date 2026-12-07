<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** N5: the part of a payment above the payoff, returned to the client. */
    public function up(): void
    {
        if (DB::table('history_types')->where('name', 'overpayment_refund')->exists()) {
            return;
        }

        DB::table('history_types')->insert([
            'name'       => 'overpayment_refund',
            'title'      => 'Գերավճարի ետվերադարձ',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('history_types')->where('name', 'overpayment_refund')->delete();
    }
};
