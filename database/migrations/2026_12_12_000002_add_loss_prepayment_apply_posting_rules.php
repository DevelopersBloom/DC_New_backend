<?php

use App\Models\ChartOfAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LP-8: a loss client's prepayment was released with the standard rules (Cr 16200NV /
 * Cr 16201NI), accounts that are 0 on a written-off loan. For a loss client:
 *   prepayment_apply_principal_loss  Dr 39920 / Cr 63015
 *   prepayment_apply_interest_loss   Dr 39920 / Cr 60120
 * The debit comes from prepayment_apply_*, the credit from the loss payment rules
 * (pay_principal_loss / pay_interest_amount_loss), so both match the rules in use.
 * Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rule = fn (string $filter) => DB::table('posting_rules')->where('business_event_filter', $filter)->first();

        $acc39920 = $rule('prepayment_apply_principal')->debit_account_id ?? ChartOfAccount::idByCode('39920');
        $acc63015 = $rule('pay_principal_loss')->credit_account_id ?? ChartOfAccount::idByCode('63015');
        $acc60120 = $rule('pay_interest_amount_loss')->credit_account_id ?? ChartOfAccount::idByCode('60120');

        foreach ([
            'prepayment_apply_principal_loss' => $acc63015,
            'prepayment_apply_interest_loss'  => $acc60120,
        ] as $filter => $credit) {
            if ($rule($filter)) {
                continue;
            }
            DB::table('posting_rules')->insert([
                'business_event_filter' => $filter,
                'debit_account_id'      => $acc39920,
                'credit_account_id'     => $credit,
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('posting_rules')
            ->whereIn('business_event_filter', ['prepayment_apply_principal_loss', 'prepayment_apply_interest_loss'])
            ->delete();
    }
};
