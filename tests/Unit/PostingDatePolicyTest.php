<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\PostingDatePolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * B15 (Q14b): any operator may backdate a payment (the payment endpoints still
 * refuse a date before the latest operation). Schedule recalculation and
 * regeneration stay admin-only. Future dates are refused for everyone.
 */
class PostingDatePolicyTest extends TestCase
{
    use DatabaseTransactions;

    private function actAs(bool $admin): void
    {
        $user = User::factory()->create();
        if ($admin) {
            $user->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']));
        }
        $this->actingAs($user, 'api');
    }

    private function status(?\Illuminate\Http\JsonResponse $response): ?string
    {
        return $response ? $response->getStatusCode() . ' ' . $response->getData(true)['error_code'] : null;
    }

    public function test_an_operator_may_backdate_a_payment(): void
    {
        $this->actAs(false);
        $policy = new PostingDatePolicy();

        $this->assertNull($policy->validatePaymentDate(now()->subDay()->toDateString()));
        $this->assertNull($policy->validatePaymentDate(now()->toDateString()));
    }

    public function test_only_an_admin_may_backdate_a_recalculation(): void
    {
        $policy    = new PostingDatePolicy();
        $yesterday = now()->subDay()->toDateString();

        $this->actAs(false);
        $this->assertSame('403 BACKDATE_NOT_ALLOWED', $this->status($policy->validate($yesterday)));
        $this->assertNull($policy->validate(now()->toDateString()));

        $this->actAs(true);
        $this->assertNull($policy->validate($yesterday));
    }

    public function test_a_future_date_is_refused_for_everyone(): void
    {
        $policy   = new PostingDatePolicy();
        $tomorrow = now()->addDay()->toDateString();

        $this->actAs(true);
        $this->assertSame('422 FUTURE_DATE', $this->status($policy->validate($tomorrow)));
        $this->assertSame('422 FUTURE_DATE', $this->status($policy->validatePaymentDate($tomorrow)));
    }
}
