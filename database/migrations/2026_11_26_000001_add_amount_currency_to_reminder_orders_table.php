<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_orders', function (Blueprint $table) {
            // Foreign-currency amount when one side of the order is a foreign-currency account.
            $table->decimal('amount_currency', 18, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('reminder_orders', function (Blueprint $table) {
            $table->dropColumn('amount_currency');
        });
    }
};
