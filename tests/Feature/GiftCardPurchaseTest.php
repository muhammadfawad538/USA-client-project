<?php

namespace Tests\Feature;

use App\Mail\GiftCardPurchased;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Services\Storefront\GiftCardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Buying a DV Gift Card for someone else.
 *
 * No payment gateway exists anywhere in this app (see SubscriptionService and
 * GiftCardService::purchaseForRecipient()'s docblocks) — this records the
 * purchase and issues the card without taking a real charge, same as every
 * other "buy" action built so far. What matters here is that the plain code
 * only ever reaches the recipient's inbox, never the purchaser's screen.
 */
class GiftCardPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    // -------------------------------------------------------------- service

    public function test_purchasing_issues_a_card_and_emails_the_recipient(): void
    {
        Mail::fake();

        $purchaser = $this->customer();

        $issued = app(GiftCardService::class)->purchaseForRecipient(
            $purchaser, 25.00, 'USD', 'Alex Friend', 'alex@example.test', 'Happy birthday!'
        );

        $this->assertSame('25.00', $issued['card']->balance);
        $this->assertSame($purchaser->id, $issued['card']->purchased_by);
        $this->assertSame('Alex Friend', $issued['card']->recipient_name);
        $this->assertSame('alex@example.test', $issued['card']->recipient_email);
        $this->assertSame('Happy birthday!', $issued['card']->gift_message);

        Mail::assertSent(GiftCardPurchased::class, function ($mail) use ($issued) {
            return $mail->hasTo('alex@example.test')
                && $mail->code === $issued['code']
                && $mail->amount === 25.00;
        });
    }

    public function test_the_purchaser_is_not_emailed_the_code(): void
    {
        Mail::fake();

        $purchaser = $this->customer();
        app(GiftCardService::class)->purchaseForRecipient(
            $purchaser, 10.00, 'USD', 'Alex Friend', 'alex@example.test'
        );

        Mail::assertNotSent(GiftCardPurchased::class, fn ($mail) => $mail->hasTo($purchaser->email));
    }

    // ---------------------------------------------------------- controller

    public function test_a_signed_in_customer_can_buy_a_gift_card(): void
    {
        Mail::fake();
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.gift-cards.purchase'), [
                'amount'          => 20,
                'recipient_name'  => 'Alex Friend',
                'recipient_email' => 'alex@example.test',
                'message'         => 'Enjoy!',
            ])
            ->assertRedirect(route('shop.gift-cards.purchase'));

        $this->assertSame(1, GiftCard::where('purchased_by', $customer->id)->count());
        Mail::assertSent(GiftCardPurchased::class);
    }

    public function test_purchasing_needs_a_signed_in_customer(): void
    {
        $this->post(route('shop.gift-cards.purchase'), [
            'amount'          => 20,
            'recipient_name'  => 'Alex Friend',
            'recipient_email' => 'alex@example.test',
        ])->assertRedirect();

        $this->assertSame(0, GiftCard::count());
    }

    public function test_an_amount_below_the_minimum_is_rejected(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.gift-cards.purchase'), [
                'amount'          => 1,
                'recipient_name'  => 'Alex Friend',
                'recipient_email' => 'alex@example.test',
            ])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, GiftCard::count());
    }

    public function test_an_amount_above_the_maximum_is_rejected(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.gift-cards.purchase'), [
                'amount'          => 5000,
                'recipient_name'  => 'Alex Friend',
                'recipient_email' => 'alex@example.test',
            ])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, GiftCard::count());
    }

    public function test_a_missing_recipient_email_is_rejected(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.gift-cards.purchase'), [
                'amount'         => 20,
                'recipient_name' => 'Alex Friend',
            ])
            ->assertSessionHasErrors('recipient_email');
    }

    public function test_the_purchase_form_needs_a_signed_in_customer(): void
    {
        $this->get(route('shop.gift-cards.purchase'))->assertRedirect();
    }

    public function test_a_signed_in_customer_sees_the_purchase_form(): void
    {
        $this->actingAs($this->customer(), 'customer')
            ->get(route('shop.gift-cards.purchase'))
            ->assertOk()
            ->assertSee('5')
            ->assertSee('10')
            ->assertSee('20')
            ->assertSee('50');
    }
}
