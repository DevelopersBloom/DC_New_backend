<?php

namespace Tests\Unit;

use App\Http\Controllers\AdminControllerNew;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Discount;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\User;
use App\Services\ContractService;
use App\Services\DiscountService;
use App\Traits\ContractTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B11 (owner: every discount waits for approval): a request changes nothing; accepting
 * it settles the penalty without a payment entry (no money came in) and keeps history
 * so it can be deleted; a discount is answered once.
 *
 * 120,000 at 0.15 %/day, 6 months, disbursed 4 months ago and nothing paid: penalty due.
 * Bare contract/client rows (no reference data locally): strict mode and FK checks are
 * relaxed; DatabaseTransactions rolls everything back.
 */
class DiscountApprovalTest extends TestCase
{
    use DatabaseTransactions;

    private Contract $contract;
    private DiscountService $discounts;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);

        $client = new Client();
        $client->forceFill(['name' => 'Discount', 'surname' => 'Approval'])->saveQuietly();

        $start = now()->subMonths(4)->toDateString();
        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 120000, 'left' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 6, 'status' => 'initial',
            'date' => $start, 'provided_at' => $start, 'deadline' => now()->addMonths(2)->toDateString(),
            'pawnshop_id' => $user->pawnshop_id,
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, $start, 1, 6);
        Payment::where('contract_id', $this->contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);

        $this->discounts = app(DiscountService::class);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function penaltyDue(): float
    {
        $calc = new class { use ContractTrait; };
        return (float) $calc->countPenalty($this->contract->id)['penalty_amount'];
    }

    private function snapshot(): array
    {
        return [
            'penalty_due' => $this->penaltyDue(),
            'payments'    => Payment::where('contract_id', $this->contract->id)->orderBy('id')
                ->get(['id', 'type', 'amount', 'status'])->toArray(),
            'entries'     => PaymentEntry::where('contract_id', $this->contract->id)->count(),
        ];
    }

    public function test_a_request_waits_and_changes_nothing(): void
    {
        $before = $this->snapshot();
        $this->assertGreaterThan(0, $before['penalty_due']);

        $discount = $this->discounts->requestDiscount(['amount' => 1000, 'contract_id' => $this->contract->id]);

        $this->assertSame(Discount::PENDING, $discount->status);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_accepting_settles_the_penalty_with_no_money_entry(): void
    {
        $penalty = $this->penaltyDue();
        $discount = $this->discounts->requestDiscount(['amount' => $penalty, 'contract_id' => $this->contract->id]);

        $this->assertNotNull($this->discounts->processDiscountResponse($discount, 'accept'));

        $this->assertEqualsWithDelta(0.0, $this->penaltyDue(), 0.01);
        $this->assertSame(0, PaymentEntry::where('contract_id', $this->contract->id)->count(), 'discount entered as money received');
        $row = Payment::where('contract_id', $this->contract->id)->where('type', 'penalty')->firstOrFail();
        $this->assertEqualsWithDelta($penalty, (float) $row->discount_amount, 0.01);
        $this->assertFalse((bool) $row->another_payer, 'the employee recorded as payer');
        $this->assertNotEmpty(json_decode(Discount::find($discount->id)->history, true));
    }

    public function test_a_discount_is_answered_once(): void
    {
        $accepted = $this->discounts->requestDiscount(['amount' => 1000, 'contract_id' => $this->contract->id]);
        $this->discounts->processDiscountResponse($accepted, 'accept');
        $after = $this->snapshot();

        $this->assertNull($this->discounts->processDiscountResponse($accepted, 'accept'));
        $this->assertNull($this->discounts->processDiscountResponse($accepted, 'reject'));
        $this->assertSame(Discount::ACCEPTED, $accepted->fresh()->status);

        $rejected = $this->discounts->requestDiscount(['amount' => 1000, 'contract_id' => $this->contract->id]);
        $this->discounts->processDiscountResponse($rejected, 'reject');
        $this->assertNull($this->discounts->processDiscountResponse($rejected, 'accept'));

        $this->assertEquals($after, $this->snapshot(), 'applied a second time');
    }

    public function test_deleting_puts_an_accepted_discount_back_and_a_pending_one_is_deleted(): void
    {
        $before = $this->snapshot();
        $accepted = $this->discounts->requestDiscount(['amount' => 1000, 'contract_id' => $this->contract->id]);
        $this->discounts->processDiscountResponse($accepted, 'accept');
        $pending = $this->discounts->requestDiscount(['amount' => 500, 'contract_id' => $this->contract->id]);

        $admin = app(AdminControllerNew::class);
        $this->assertSame(200, $admin->deleteDiscount($pending->id)->getStatusCode());
        $this->assertSame(200, $admin->deleteDiscount($accepted->id)->getStatusCode());

        $after = $this->snapshot();
        $this->assertEquals($before['penalty_due'], $after['penalty_due']);
        $this->assertEquals($before['entries'], $after['entries']);
        $this->assertSame(0, Discount::whereIn('id', [$accepted->id, $pending->id])->count());
    }
}
