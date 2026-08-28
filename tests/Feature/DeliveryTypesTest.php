<?php

namespace Tests\Feature;

use App\Models\OrderDelivery;
use App\Services\Fulfilment\DeliveryRecorder;
use App\Services\Suppliers\Connectors\CodesWholesaleConnector;
use App\Services\Suppliers\Connectors\ReloadlyConnector;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Delivery must not assume a CD key.
 *
 * The client's requirement, 10 Aug: support "Text String, Redemption URL, or OAuth
 * Callback Link" so that a publisher changing how it hands over digital items does
 * not need a schema change here.
 */
class DeliveryTypesTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------- typing a value

    public function test_a_plain_code_is_typed_as_a_code(): void
    {
        $item = DeliveredItem::fromSupplier('ABCD-EFGH-IJKL');

        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $item->type);
        $this->assertFalse($item->isLink());
    }

    public function test_a_link_is_typed_as_a_redemption_url(): void
    {
        $item = DeliveredItem::fromSupplier('https://redeem.example.com/claim/abc123');

        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $item->type);
        $this->assertTrue($item->isLink());
    }

    /** An OAuth-style callback is distinguished from an ordinary redemption link. */
    public function test_an_oauth_callback_is_recognised(): void
    {
        $this->assertSame(
            DeliveredItem::TYPE_OAUTH_CALLBACK,
            DeliveredItem::fromSupplier('https://publisher.example.com/redeem?code=xyz&state=abc')->type,
            'A callback carrying OAuth parameters is not a plain redemption link'
        );

        $this->assertSame(
            DeliveredItem::TYPE_OAUTH_CALLBACK,
            DeliveredItem::fromSupplier('https://publisher.example.com/oauth/authorize/abc')->type
        );
    }

    /** A supplier that states its own type is believed. */
    public function test_a_declared_type_wins_over_inference(): void
    {
        $this->assertSame(
            DeliveredItem::TYPE_REDEMPTION_URL,
            DeliveredItem::fromSupplier('ABCD-1234', DeliveredItem::TYPE_REDEMPTION_URL)->type
        );
    }

    /**
     * An unrecognised declared type falls back to inference. Storing whatever a
     * supplier invents would mean the storefront gets a type it cannot render.
     */
    public function test_an_unknown_declared_type_is_not_trusted(): void
    {
        $this->assertSame(
            DeliveredItem::TYPE_TEXT_CODE,
            DeliveredItem::fromSupplier('ABCD-1234', 'something_invented')->type
        );
    }

    /** Delivered values are what the buyer paid for and must not appear in logs. */
    public function test_delivered_values_are_masked_for_display(): void
    {
        $this->assertStringNotContainsString(
            'EFGH',
            DeliveredItem::fromSupplier('ABCD-EFGH-IJKL')->masked()
        );

        $this->assertStringNotContainsString(
            'secret-token',
            DeliveredItem::fromSupplier('https://redeem.example.com/claim/secret-token')->masked()
        );
    }

    // ------------------------------------------------------ connector output

    public function test_relograde_deliveries_are_typed(): void
    {
        $deliveries = RelogradeConnector::extractDeliveries([
            'items' => [[
                'codes' => [
                    ['code' => 'PLAIN-KEY-1'],
                    ['code' => 'https://redeem.example.com/claim/abc'],
                    'BARE-STRING-KEY',
                ],
            ]],
        ]);

        $this->assertCount(3, $deliveries);
        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $deliveries[0]->type);
        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[1]->type);
        $this->assertSame('BARE-STRING-KEY', $deliveries[2]->value);
    }

    /** A link is the delivery when there is no code beside it. */
    public function test_relograde_uses_the_link_when_no_code_is_given(): void
    {
        $deliveries = RelogradeConnector::extractDeliveries([
            'items' => [['codes' => [['url' => 'https://redeem.example.com/claim/xyz']]]],
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[0]->type);
    }

    /**
     * A card number without its PIN cannot be redeemed, so the PIN travels with the
     * delivery rather than being dropped.
     */
    public function test_reloadly_keeps_the_pin_with_the_card_number(): void
    {
        $deliveries = ReloadlyConnector::extractDeliveries([
            'cards' => [['cardNumber' => '1234-5678', 'pinCode' => '9999']],
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertSame('1234-5678', $deliveries[0]->value);
        $this->assertSame('9999', $deliveries[0]->meta['pin']);
    }

    /** Where both are present the number is the delivery and the link is kept beside it. */
    public function test_reloadly_prefers_the_card_number_but_keeps_the_link(): void
    {
        $deliveries = ReloadlyConnector::extractDeliveries([
            'cards' => [[
                'cardNumber'    => '1234-5678',
                'redemptionUrl' => 'https://reloadly.example.com/redeem/abc',
            ]],
        ]);

        $this->assertSame('1234-5678', $deliveries[0]->value);
        $this->assertSame(DeliveredItem::TYPE_TEXT_CODE, $deliveries[0]->type);
        $this->assertSame('https://reloadly.example.com/redeem/abc', $deliveries[0]->meta['redemption_url']);
    }

    /** A card delivered only as a link is still a delivery. */
    public function test_reloadly_falls_back_to_the_redemption_link(): void
    {
        $deliveries = ReloadlyConnector::extractDeliveries([
            'cards' => [['redemptionUrl' => 'https://reloadly.example.com/redeem/abc']],
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $deliveries[0]->type);
    }

    /**
     * CodesWholesale's link points at a file we download with our own credentials,
     * not somewhere the buyer goes. Handing it over would give the buyer a URL that
     * does not work for them.
     */
    public function test_codeswholesale_does_not_pass_off_a_download_link_as_a_redemption_url(): void
    {
        $deliveries = CodesWholesaleConnector::extractDeliveries([
            'orderId'  => 'CW-1',
            'products' => [['codes' => [
                ['code' => 'REAL-KEY-1'],
                ['link' => 'https://api.codeswholesale.com/files/secret.png'],
            ]]],
        ]);

        $this->assertCount(1, $deliveries);
        $this->assertSame('REAL-KEY-1', $deliveries[0]->value);
    }

    // ---------------------------------------------------------- persistence

    public function test_a_delivery_survives_a_round_trip_through_the_database(): void
    {
        $delivery = OrderDelivery::create([
            'marketplace'     => 'g2g',
            'order_reference' => 'ORDER-1',
            'delivery_type'   => DeliveredItem::TYPE_REDEMPTION_URL,
            'delivery_value'  => 'https://redeem.example.com/claim/abc',
            'delivery_meta'   => ['expires_at' => '2026-12-31'],
            'supplier_key'    => 'relograde',
        ]);

        $item = $delivery->fresh()->toDeliveredItem();

        $this->assertSame(DeliveredItem::TYPE_REDEMPTION_URL, $item->type);
        $this->assertSame('https://redeem.example.com/claim/abc', $item->value);
        $this->assertSame('2026-12-31', $item->meta['expires_at']);
        $this->assertSame('Redemption link', $delivery->typeLabel());
    }

    /** One order can deliver several items, each in a different form. */
    public function test_one_order_can_carry_mixed_delivery_types(): void
    {
        app(DeliveryRecorder::class)->record('g2g', 'ORDER-MIX', [
            DeliveredItem::fromSupplier('ABCD-1234'),
            DeliveredItem::fromSupplier('https://redeem.example.com/a'),
            DeliveredItem::fromSupplier('https://publisher.example.com/oauth/cb?code=1'),
        ]);

        $stored = OrderDelivery::forOrder('g2g', 'ORDER-MIX')->get();

        $this->assertCount(3, $stored);
        $this->assertEqualsCanonicalizing(
            [DeliveredItem::TYPE_TEXT_CODE, DeliveredItem::TYPE_REDEMPTION_URL, DeliveredItem::TYPE_OAUTH_CALLBACK],
            $stored->pluck('delivery_type')->all()
        );
    }

    /**
     * G2G retries webhook deliveries. A retry that reaches the recorder must not
     * give the buyer's code to them twice.
     */
    public function test_recording_the_same_delivery_twice_stores_it_once(): void
    {
        $recorder = app(DeliveryRecorder::class);
        $items    = [DeliveredItem::fromSupplier('ABCD-1234')];

        $this->assertSame(1, $recorder->record('g2g', 'ORDER-DUP', $items));
        $this->assertSame(0, $recorder->record('g2g', 'ORDER-DUP', $items), 'A repeat must record nothing');

        $this->assertSame(1, OrderDelivery::forOrder('g2g', 'ORDER-DUP')->count());
    }

    /** The same code against a different order is a different delivery. */
    public function test_the_duplicate_guard_is_scoped_to_one_order(): void
    {
        $recorder = app(DeliveryRecorder::class);
        $items    = [DeliveredItem::fromSupplier('ABCD-1234')];

        $recorder->record('g2g', 'ORDER-A', $items);

        $this->assertSame(1, $recorder->record('g2g', 'ORDER-B', $items));
    }

    /** Deliveries are keyed by marketplace too, so G2A is not confused with G2G. */
    public function test_deliveries_are_scoped_per_marketplace(): void
    {
        $recorder = app(DeliveryRecorder::class);
        $items    = [DeliveredItem::fromSupplier('ABCD-1234')];

        $recorder->record('g2g', 'ORDER-1', $items);
        $recorder->record('g2a', 'ORDER-1', $items);

        $this->assertSame(1, OrderDelivery::forOrder('g2g', 'ORDER-1')->count());
        $this->assertSame(1, OrderDelivery::forOrder('g2a', 'ORDER-1')->count());
    }

    public function test_an_empty_delivery_is_not_recorded(): void
    {
        $recorded = app(DeliveryRecorder::class)->record('g2g', 'ORDER-EMPTY', [
            new DeliveredItem(value: '   '),
        ]);

        $this->assertSame(0, $recorded);
        $this->assertSame(0, OrderDelivery::forOrder('g2g', 'ORDER-EMPTY')->count());
    }

    /** The delivered value must not leak through a model dump into a log or response. */
    public function test_the_delivered_value_is_hidden_from_serialisation(): void
    {
        $delivery = OrderDelivery::create([
            'marketplace'    => 'g2g',
            'order_reference' => 'ORDER-2',
            'delivery_type'  => DeliveredItem::TYPE_TEXT_CODE,
            'delivery_value' => 'SECRET-KEY-1234',
        ]);

        $this->assertStringNotContainsString('SECRET-KEY-1234', json_encode($delivery->toArray()));
    }
}
