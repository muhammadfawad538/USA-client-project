<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\GiftCardMovement;
use App\Services\Storefront\GiftCardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DV gift cards.
 *
 * A gift card is a bearer instrument: whoever reads the code can spend it. Everything
 * awkward about this file follows from that.
 *
 * The code is never stored, only its hash, so a copy of the database is not a copy of
 * the float. The consequence is that a code cannot be re-sent to a customer who loses
 * it, which is a real cost and the right trade.
 *
 * And the public balance form gives the same answer for an unknown code as for a
 * cancelled one, so it cannot be used to find out which codes exist.
 */
class GiftCardTest extends TestCase
{
    use RefreshDatabase;

    private function service(): GiftCardService
    {
        return app(GiftCardService::class);
    }

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    // ------------------------------------------------------------- issuing

    public function test_a_card_is_issued_with_its_balance(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->assertSame('50.00', $card->balance);
        $this->assertSame('EUR', $card->currency);
        $this->assertNotEmpty($code);
        $this->assertSame(1, $card->movements()->count());
    }

    /**
     * The code itself is never written down.
     *
     * A leaked database should not be a leaked float, so only a hash and the last four
     * characters are kept.
     */
    public function test_the_plain_code_is_not_stored(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $stored = DB::table('gift_cards')->first();

        $this->assertNotSame($code, $stored->code_hash);
        $this->assertStringNotContainsString(str_replace('-', '', $code), json_encode($stored));
    }

    /** Enough to recognise a card in a list, not enough to spend it. */
    public function test_a_card_is_shown_masked(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->assertStringEndsWith(substr($code, -4), $card->maskedCode());
        $this->assertStringContainsString('••••', $card->maskedCode());
    }

    /** Codes are read off a card by hand, so typing gets forgiven. */
    public function test_a_code_is_found_however_it_was_typed(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->assertNotNull($this->service()->find(strtolower($code)));
        $this->assertNotNull($this->service()->find(str_replace('-', '', $code)));
        $this->assertNotNull($this->service()->find(' '.$code.' '));
    }

    // ------------------------------------------------------------ checking

    public function test_a_balance_can_be_checked(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $result = $this->service()->check($code);

        $this->assertTrue($result['found']);
        $this->assertSame(50.0, $result['balance']);
    }

    /**
     * An unknown code and a cancelled one look identical.
     *
     * Otherwise the public form becomes a way of discovering which codes exist.
     */
    public function test_a_cancelled_card_is_indistinguishable_from_an_unknown_one(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(50.00, 'EUR');
        $card->update(['status' => GiftCard::STATUS_CANCELLED]);

        $cancelled = $this->service()->check($code);
        $unknown   = $this->service()->check('DV-AAAA-BBBB-CCCC-DDDD');

        $this->assertSame($unknown['message'], $cancelled['message']);
        $this->assertFalse($cancelled['found']);
    }

    public function test_an_expired_card_says_so(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(50.00, 'EUR');
        $card->update(['expires_at' => now()->subDay()]);

        $this->assertSame('expired', $this->service()->check($code)['status']);
    }

    // ----------------------------------------------------------- spending

    /** The client's ask: "use what remains as part of their checkout". */
    public function test_a_card_can_be_spent_in_part(): void
    {
        ['card' => $card] = $this->service()->issue(50.00, 'EUR');

        $this->assertSame(20.0, $this->service()->redeem($card, 20.00, 'EUR'));
        $this->assertSame('30.00', $card->fresh()->balance);
    }

    /** Asking for more than is left takes what is there and reports it. */
    public function test_spending_more_than_the_balance_takes_only_what_is_left(): void
    {
        ['card' => $card] = $this->service()->issue(20.00, 'EUR');

        $this->assertSame(20.0, $this->service()->redeem($card, 75.00, 'EUR'));
        $this->assertSame('0.00', $card->fresh()->balance);
        $this->assertSame(GiftCard::STATUS_SPENT, $card->fresh()->status);
    }

    /**
     * Currency has to match.
     *
     * Converting a gift card at checkout would mean picking a rate on money we already
     * took, and a customer would rightly dispute it.
     */
    public function test_a_card_cannot_be_spent_in_another_currency(): void
    {
        ['card' => $card] = $this->service()->issue(50.00, 'EUR');

        $this->assertSame(0.0, $this->service()->redeem($card, 20.00, 'USD'));
        $this->assertSame('50.00', $card->fresh()->balance);
    }

    public function test_an_expired_card_cannot_be_spent(): void
    {
        ['card' => $card] = $this->service()->issue(50.00, 'EUR');
        $card->update(['expires_at' => now()->subDay()]);

        $this->assertSame(0.0, $this->service()->redeem($card->fresh(), 10.00, 'EUR'));
    }

    public function test_a_cancelled_card_cannot_be_spent(): void
    {
        ['card' => $card] = $this->service()->issue(50.00, 'EUR');
        $card->update(['status' => GiftCard::STATUS_CANCELLED]);

        $this->assertSame(0.0, $this->service()->redeem($card->fresh(), 10.00, 'EUR'));
    }

    /**
     * Every movement is written down with the balance that followed it.
     *
     * A dispute about a gift card is a dispute about money already taken, so the
     * history has to be able to answer it rather than argue with it.
     */
    public function test_every_movement_records_the_balance_that_followed_it(): void
    {
        ['card' => $card] = $this->service()->issue(50.00, 'EUR');

        $this->service()->redeem($card, 20.00, 'EUR');
        $this->service()->redeem($card->fresh(), 5.00, 'EUR');

        $balances = $card->movements()->orderBy('id')->pluck('balance_after')->map(fn ($b) => (float) $b);

        $this->assertSame([50.0, 30.0, 25.0], $balances->all());
    }

    /** A refund puts value back and brings a spent card back to life. */
    public function test_a_refund_returns_value_to_the_card(): void
    {
        ['card' => $card] = $this->service()->issue(20.00, 'EUR');
        $this->service()->redeem($card, 20.00, 'EUR');

        $this->service()->refund($card->fresh(), 20.00);

        $this->assertSame('20.00', $card->fresh()->balance);
        $this->assertSame(GiftCard::STATUS_ACTIVE, $card->fresh()->status);
        $this->assertSame(1, GiftCardMovement::where('type', GiftCardMovement::TYPE_REFUND)->count());
    }

    // ------------------------------------------------------------ claiming

    public function test_a_customer_can_claim_a_card(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');
        $customer = $this->customer();

        $card = $this->service()->claim($code, $customer);

        $this->assertNotNull($card);
        $this->assertSame($customer->id, $card->claimed_by);
    }

    /**
     * First claim wins.
     *
     * The balance belongs to whoever claimed it, and moving it to a second account
     * would be taking it from the first.
     */
    public function test_a_card_already_on_an_account_cannot_be_claimed_by_someone_else(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->service()->claim($code, $this->customer());

        $this->assertNull($this->service()->claim($code, $this->customer('other@example.test')));
    }

    public function test_a_spent_card_cannot_be_claimed(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(20.00, 'EUR');
        $this->service()->redeem($card, 20.00, 'EUR');

        $this->assertNull($this->service()->claim($code, $this->customer()));
    }

    // -------------------------------------------------------------- screen

    public function test_anyone_holding_a_code_can_check_it(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->post(route('shop.gift-cards.check'), ['code' => $code])->assertRedirect();

        $this->get(route('shop.gift-cards'))
            ->assertOk()
            ->assertSee('50.00 EUR');
    }

    public function test_claiming_needs_a_signed_in_customer(): void
    {
        ['code' => $code] = $this->service()->issue(50.00, 'EUR');

        $this->post(route('shop.gift-cards.claim'), ['code' => $code])->assertRedirect(route('shop.login'));
    }

    public function test_a_customer_sees_the_cards_on_their_account(): void
    {
        ['card' => $card, 'code' => $code] = $this->service()->issue(50.00, 'EUR');
        $customer = $this->customer();
        $this->service()->claim($code, $customer);

        $this->actingAs($customer, 'customer')
            ->get(route('shop.gift-cards'))
            ->assertOk()
            ->assertSee($card->code_last_four)
            ->assertSee('50.00 EUR');
    }
}
