<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * C15-5: pawnshops.cashbox and bank_cashbox were int(11), so the luma of every
 * operation were cut off (an NDM interest repayment of 88,766.13 moved the bank box
 * by 88,766). Deals and orders already keep decimal(20,2). Existing values stay as
 * they are; luma lost earlier are not recovered here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pawnshops MODIFY cashbox DECIMAL(20,2) NULL, MODIFY bank_cashbox DECIMAL(20,2) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pawnshops MODIFY cashbox INT NULL, MODIFY bank_cashbox INT NULL');
    }
};
