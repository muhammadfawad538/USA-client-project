<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\Storefront\StoreCreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreCreditLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
    }

    private function ledger(): StoreCreditLedger
    {
        return app(StoreCreditLedger::class);
    }

    public function test_credit_is_granted_and_balanced(): void
    {
        $customer = $this->customer();
        $this->ledger()->grant($customer, 10.00, 'USD', 'subscription_monthly');

        $this->assertSame(10.0, $this->ledger()->balance($customer, 'USD'));
    }

    public function test_a_zero_or_negative_grant_is_ignored(): void
    {
        $customer = $this->customer();

        $this->assertNull($this->ledger()->grant($customer, 0, 'USD', 'subscription_monthly'));
        $this->assertSame(0.0, $this->ledger()->balance($customer, 'USD'));
    }

    public function test_redeeming_is_partial_and_reports_what_it_covered(): void
    {
        $customer = $this->customer();
        $this->ledger()->grant($customer, 10.00, 'USD', 'subscription_monthly');

        $taken = $this->ledger()->redeem($customer, 25.00, 'USD');

        $this->assertSame(10.0, $taken);
        $this->assertSame(0.0, $this->ledger()->balance($customer, 'USD'));
    }

    public function test_redemption_spends_the_grant_closest_to_expiry_first(): void
    {
        $customer = $this->customer();

        $soon = $this->ledger()->grant($customer, 5.00, 'USD', 'subscription_signup');
        $soon->update(['expires_at' => now()->addDays(3)]);

        $later = $this->ledger()->grant($customer, 5.00, 'USD', 'subscription_monthly');
        $later->update(['expires_at' => now()->addMonths(3)]);

        $this->ledger()->redeem($customer, 5.00, 'USD');

        $this->assertSame('0.00', $soon->fresh()->amount_remaining);
        $this->assertSame('5.00', $later->fresh()->amount_remaining);
    }

    public function test_a_currency_mismatch_redeems_nothing(): void
    {
        $customer = $this->customer();
        $this->ledger()->grant($customer, 10.00, 'USD', 'subscription_monthly');

        $this->assertSame(0.0, $this->ledger()->redeem($customer, 10.00, 'EUR'));
    }

    public function test_expired_credit_is_retired_and_reported(): void
    {
        $customer = $this->customer();
        $grant    = $this->ledger()->grant($customer, 10.00, 'USD', 'subscription_monthly');
        $grant->update(['expires_at' => now()->subDay()]);

        $this->assertSame(10.0, $this->ledger()->expire());
        $this->assertSame(0.0, $this->ledger()->balance($customer, 'USD'));
    }

    public function test_the_expiry_command_runs(): void
    {
        $customer = $this->customer();
        $this->ledger()->grant($customer, 10.00, 'USD', 'subscription_monthly')
            ->update(['expires_at' => now()->subDay()]);

        $this->artisan('store-credit:expire')->assertExitCode(0);

        $this->assertSame(0.0, $this->ledger()->balance($customer, 'USD'));
    }
}
