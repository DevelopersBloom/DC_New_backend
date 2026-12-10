<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentControllerNew;
use App\Http\Requests\PaymentRequest;
use App\Models\Contract;
use App\Models\Deal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * B14: make-payment books the payment on posting_date when it is given (it was
 * validated but never read); contract_created_date still works; posting_date wins
 * when both are sent. Both are Y-m-d.
 */
class MakePaymentPostingDateTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private function postingDate(array $input): string
    {
        $method = new \ReflectionMethod(PaymentControllerNew::class, 'postingDate');
        $method->setAccessible(true);

        return $method->invoke(null, Request::create('/', 'POST', $input));
    }

    public function test_the_date_comes_from_posting_date_then_contract_created_date_then_today(): void
    {
        $this->assertSame('2026-11-20', $this->postingDate(['posting_date' => '2026-11-20']));
        $this->assertSame('2026-11-21', $this->postingDate(['contract_created_date' => '2026-11-21']));
        $this->assertSame('2026-11-20', $this->postingDate(['posting_date' => '2026-11-20', 'contract_created_date' => '2026-11-21']));
        $this->assertSame(now()->toDateString(), $this->postingDate([]));
    }

    public function test_dates_must_be_y_m_d(): void
    {
        $rules = (new PaymentRequest())->rules();
        $base  = ['contract_id' => 1, 'amount' => 1000, 'cash' => false];

        $this->assertArrayHasKey('posting_date', Validator::make($base + ['posting_date' => '20.11.2026'], $rules)->errors()->toArray());
        $this->assertArrayHasKey('contract_created_date', Validator::make($base + ['contract_created_date' => '20.11.2026'], $rules)->errors()->toArray());
        $this->assertArrayNotHasKey('posting_date', Validator::make($base + ['posting_date' => '2026-11-20'], $rules)->errors()->toArray());
    }

    /** End to end (needs reference data: runs on the QA database). */
    public function test_make_payment_is_booked_on_posting_date(): void
    {
        $this->bootLoanApplicationWorld();
        $user = $this->userWith(['create_contract', 'pay_contract_amount', 'make_contract_payment']);
        // Only admins may backdate (PostingDatePolicy, Q14b).
        $user->assignRole(\Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']));
        $h = $this->authHeaders($user);

        $res = $this->postJson('/api/contracts', [
            'type' => 'individual', 'name' => 'Test', 'surname' => 'Posting', 'phone' => '+37411000000',
            'gender' => 'MALE', 'document_type' => 'ID_CARD', 'passport_series' => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01', 'passport_issued' => '2020-01-01 police', 'date_of_birth' => '1990-01-01',
            'residency_status' => 'resident', 'estimated_amount' => 160000, 'provided_amount' => 120000, 'deadline' => 3,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5, 'payment_type' => 'amortized',
            'category_id' => $this->category->id,
            'items' => [['category_id' => $this->category->id, 'subcategory' => 'Ring', 'weight' => 10, 'clear_weight' => 9, 'hallmark' => '585']],
        ], $h);
        $res->assertCreated();
        $contract = Contract::findOrFail($res->json('contract_id'));
        $this->postJson('/api/contracts/pay-amount', [
            'contract_id' => $contract->id, 'contract_created_date' => now()->subDays(10)->toDateString(),
        ], $h)->assertOk();

        $postingDate = now()->subDays(2)->toDateString();
        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false, 'posting_date' => $postingDate,
        ], $h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $deal = Deal::where('contract_id', $contract->id)->where('filter_type', 'payment')->firstOrFail();
        $this->assertSame($postingDate, \Carbon\Carbon::parse($deal->date)->toDateString());
    }
}
