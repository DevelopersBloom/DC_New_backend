<?php

use App\Models\ChartOfAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LP-2: a loss client's penalty had one rule, pay_penalty_amount_loss (Dr 10000 cash /
 * Cr 60120), used for bank payments too, so a bank penalty was booked to the cash
 * account. As for interest (pay_interest_amount_loss / _loss_cash):
 *   pay_penalty_amount_loss       Dr 102101 (bank) / Cr 60120
 *   pay_penalty_amount_loss_cash  Dr 10000  (cash) / Cr 60120
 * Journals already posted keep their accounts. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $bank = ChartOfAccount::idByCode('102101');
        $cash = ChartOfAccount::idByCode('10000');

        $loss = DB::table('posting_rules')->where('business_event_filter', 'pay_penalty_amount_loss')->first();
        $credit = $loss->credit_account_id ?? ChartOfAccount::idByCode('60120');

        if (!DB::table('posting_rules')->where('business_event_filter', 'pay_penalty_amount_loss_cash')->exists()) {
            DB::table('posting_rules')->insert([
                'business_event_filter' => 'pay_penalty_amount_loss_cash',
                'debit_account_id'      => $cash,
                'credit_account_id'     => $credit,
                'debit_partner'         => $loss->debit_partner ?? null,
                'credit_partner'        => $loss->credit_partner ?? null,
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);
        }

        // The cash rule moved above; this one becomes the bank rule. Only a debit still
        // on the cash account (or none) is changed, never one set by hand to another.
        if ($loss && $bank && ($loss->debit_account_id === null || (int) $loss->debit_account_id === (int) $cash)) {
            DB::table('posting_rules')->where('id', $loss->id)->update([
                'debit_account_id' => $bank,
                'updated_at'       => now(),
            ]);
        }
    }

    public function down(): void
    {
        $bank = ChartOfAccount::idByCode('102101');
        $cash = ChartOfAccount::idByCode('10000');

        DB::table('posting_rules')->where('business_event_filter', 'pay_penalty_amount_loss_cash')->delete();

        if ($bank && $cash) {
            DB::table('posting_rules')
                ->where('business_event_filter', 'pay_penalty_amount_loss')
                ->where('debit_account_id', $bank)
                ->update(['debit_account_id' => $cash, 'updated_at' => now()]);
        }
    }
};
