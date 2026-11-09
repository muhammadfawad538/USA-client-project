<?php

namespace Tests\Unit;

use App\Helpers\OrderDisplayLabel;
use Carbon\Carbon;
use Tests\TestCase;

class OrderDisplayLabelTest extends TestCase
{
    private function assertLabel(
        ?string $fulfillmentStatus,
        ?Carbon $paymentConfirmedAt,
        ?string $orderStatus,
        string $expectedLabel,
        string $expectedType,
        string $marketplace = 'g2g'
    ): void {
        $result = OrderDisplayLabel::label($fulfillmentStatus, $paymentConfirmedAt, $orderStatus, $marketplace);
        $this->assertSame($expectedLabel, $result['label'], "Label mismatch for {$fulfillmentStatus}/{$paymentConfirmedAt}/{$orderStatus}");
        $this->assertSame($expectedType, $result['type'], "Type mismatch for {$fulfillmentStatus}/{$paymentConfirmedAt}/{$orderStatus}");
    }

    // Purchased and claimed first
    public function test_purchased_any_any(): void
    {
        $this->assertLabel('purchased', Carbon::now(), 'completed', 'Purchased', 'purchased');
        $this->assertLabel('purchased', null, 'unpaid', 'Purchased', 'purchased');
        $this->assertLabel('purchased', null, null, 'Purchased', 'purchased');
    }

    public function test_claimed_any_any(): void
    {
        $this->assertLabel('claimed', Carbon::now(), 'completed', 'In progress', 'in_progress');
        $this->assertLabel('claimed', null, 'unpaid', 'In progress', 'in_progress');
        $this->assertLabel('claimed', null, null, 'In progress', 'in_progress');
    }

    // Cancelled/refunded for every fulfillment_status
    public function test_held_null_cancelled(): void
    {
        $this->assertLabel('held', null, 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_null_order_cancelled(): void
    {
        $this->assertLabel('held', null, 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_null_refunded(): void
    {
        $this->assertLabel('held', null, 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_null_order_refunded(): void
    {
        $this->assertLabel('held', null, 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_not_null_cancelled(): void
    {
        $this->assertLabel('held', Carbon::now(), 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_not_null_order_cancelled(): void
    {
        $this->assertLabel('held', Carbon::now(), 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_not_null_refunded(): void
    {
        $this->assertLabel('held', Carbon::now(), 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_held_not_null_order_refunded(): void
    {
        $this->assertLabel('held', Carbon::now(), 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_null_cancelled(): void
    {
        $this->assertLabel('unknown', null, 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_null_order_cancelled(): void
    {
        $this->assertLabel('unknown', null, 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_null_refunded(): void
    {
        $this->assertLabel('unknown', null, 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_null_order_refunded(): void
    {
        $this->assertLabel('unknown', null, 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_not_null_cancelled(): void
    {
        $this->assertLabel('unknown', Carbon::now(), 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_not_null_order_cancelled(): void
    {
        $this->assertLabel('unknown', Carbon::now(), 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_not_null_refunded(): void
    {
        $this->assertLabel('unknown', Carbon::now(), 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_unknown_not_null_order_refunded(): void
    {
        $this->assertLabel('unknown', Carbon::now(), 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_not_null_cancelled(): void
    {
        $this->assertLabel(null, Carbon::now(), 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_not_null_order_cancelled(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_not_null_refunded(): void
    {
        $this->assertLabel(null, Carbon::now(), 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_not_null_order_refunded(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_null_cancelled(): void
    {
        $this->assertLabel(null, null, 'cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_null_order_cancelled(): void
    {
        $this->assertLabel(null, null, 'order.cancelled', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_null_refunded(): void
    {
        $this->assertLabel(null, null, 'refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    public function test_null_null_order_refunded(): void
    {
        $this->assertLabel(null, null, 'order.refunded', 'Cancelled or refunded - nothing to do', 'cancelled');
    }

    // Held with payment_confirmed_at
    public function test_held_not_null_any(): void
    {
        $this->assertLabel('held', Carbon::now(), 'completed', 'Held - not bought yet. Retry it, or push a code by hand', 'held');
        $this->assertLabel('held', Carbon::now(), 'delivering', 'Held - not bought yet. Retry it, or push a code by hand', 'held');
        $this->assertLabel('held', Carbon::now(), 'unpaid', 'Held - not bought yet. Retry it, or push a code by hand', 'held');
        $this->assertLabel('held', Carbon::now(), null, 'Held - not bought yet. Retry it, or push a code by hand', 'held');
    }

    // Held with null payment_confirmed_at - delivering statuses
    public function test_held_null_delivering(): void
    {
        $this->assertLabel('held', null, 'delivering', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_held_null_order_delivery_status(): void
    {
        $this->assertLabel('held', null, 'order.delivery_status', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_held_null_order_api_delivery(): void
    {
        $this->assertLabel('held', null, 'order.api_delivery', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    // Held with null payment_confirmed_at - completed statuses
    public function test_held_null_completed(): void
    {
        $this->assertLabel('held', null, 'completed', 'Marketplace shows completed - check whether it was fulfilled', 'warning');
    }

    public function test_held_null_order_completed(): void
    {
        $this->assertLabel('held', null, 'order.completed', 'Marketplace shows completed - check whether it was fulfilled', 'warning');
    }

    public function test_held_null_success(): void
    {
        $this->assertLabel('held', null, 'success', 'Marketplace shows completed - check whether it was fulfilled', 'warning');
    }

    public function test_held_null_delivered(): void
    {
        $this->assertLabel('held', null, 'delivered', 'Marketplace shows completed - check whether it was fulfilled', 'warning');
    }

    // Held with null payment_confirmed_at - to_deliver
    public function test_held_null_to_deliver(): void
    {
        $this->assertLabel('held', null, 'to_deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_held_null_to_deliver_space(): void
    {
        $this->assertLabel('held', null, 'to deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    // Held with null payment_confirmed_at - awaiting_confirmation and order.confirmed
    public function test_held_null_awaiting_confirmation(): void
    {
        $this->assertLabel('held', null, 'awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_held_null_order_awaiting_confirmation(): void
    {
        $this->assertLabel('held', null, 'order.awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_held_null_order_confirmed(): void
    {
        $this->assertLabel('held', null, 'order.confirmed', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Held with null payment_confirmed_at - pending
    public function test_held_null_pending(): void
    {
        $this->assertLabel('held', null, 'pending', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Held with null payment_confirmed_at - unpaid statuses
    public function test_held_null_unpaid(): void
    {
        $this->assertLabel('held', null, 'unpaid', 'Held, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    public function test_held_null_order_created(): void
    {
        $this->assertLabel('held', null, 'order.created', 'Held, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    public function test_held_null_payment_not_received(): void
    {
        $this->assertLabel('held', null, 'payment_not_received', 'Held, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    // Held with null payment_confirmed_at - order.case_opened
    public function test_held_null_order_case_opened(): void
    {
        $this->assertLabel('held', null, 'order.case_opened', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Held with null payment_confirmed_at - other/unknown
    public function test_held_null_other_unknown(): void
    {
        $this->assertLabel('held', null, 'weird_status', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
        $this->assertLabel('held', null, null, 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Unknown with payment_confirmed_at
    public function test_unknown_not_null_any(): void
    {
        $this->assertLabel('unknown', Carbon::now(), 'completed', 'Supplier may have charged - check their account and reconcile', 'reconciling');
        $this->assertLabel('unknown', Carbon::now(), 'delivering', 'Supplier may have charged - check their account and reconcile', 'reconciling');
        $this->assertLabel('unknown', Carbon::now(), 'unpaid', 'Supplier may have charged - check their account and reconcile', 'reconciling');
        $this->assertLabel('unknown', Carbon::now(), null, 'Supplier may have charged - check their account and reconcile', 'reconciling');
    }

    // Unknown with null payment_confirmed_at - delivering statuses
    public function test_unknown_null_delivering(): void
    {
        $this->assertLabel('unknown', null, 'delivering', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_unknown_null_order_delivery_status(): void
    {
        $this->assertLabel('unknown', null, 'order.delivery_status', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_unknown_null_order_api_delivery(): void
    {
        $this->assertLabel('unknown', null, 'order.api_delivery', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    // Unknown with null payment_confirmed_at - completed statuses
    public function test_unknown_null_completed(): void
    {
        $this->assertLabel('unknown', null, 'completed', 'Marketplace shows completed - reconcile supplier charge', 'warning');
    }

    public function test_unknown_null_order_completed(): void
    {
        $this->assertLabel('unknown', null, 'order.completed', 'Marketplace shows completed - reconcile supplier charge', 'warning');
    }

    public function test_unknown_null_success(): void
    {
        $this->assertLabel('unknown', null, 'success', 'Marketplace shows completed - reconcile supplier charge', 'warning');
    }

    public function test_unknown_null_delivered(): void
    {
        $this->assertLabel('unknown', null, 'delivered', 'Marketplace shows completed - reconcile supplier charge', 'warning');
    }

    // Unknown with null payment_confirmed_at - to_deliver
    public function test_unknown_null_to_deliver(): void
    {
        $this->assertLabel('unknown', null, 'to_deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_unknown_null_to_deliver_space(): void
    {
        $this->assertLabel('unknown', null, 'to deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    // Unknown with null payment_confirmed_at - awaiting_confirmation and order.confirmed
    public function test_unknown_null_awaiting_confirmation(): void
    {
        $this->assertLabel('unknown', null, 'awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_unknown_null_order_awaiting_confirmation(): void
    {
        $this->assertLabel('unknown', null, 'order.awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_unknown_null_order_confirmed(): void
    {
        $this->assertLabel('unknown', null, 'order.confirmed', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Unknown with null payment_confirmed_at - pending
    public function test_unknown_null_pending(): void
    {
        $this->assertLabel('unknown', null, 'pending', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Unknown with null payment_confirmed_at - unpaid statuses
    public function test_unknown_null_unpaid(): void
    {
        $this->assertLabel('unknown', null, 'unpaid', 'Needs reconciling, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    public function test_unknown_null_order_created(): void
    {
        $this->assertLabel('unknown', null, 'order.created', 'Needs reconciling, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    public function test_unknown_null_payment_not_received(): void
    {
        $this->assertLabel('unknown', null, 'payment_not_received', 'Needs reconciling, but the marketplace shows it unpaid - check the order', 'inconsistent');
    }

    // Unknown with null payment_confirmed_at - order.case_opened
    public function test_unknown_null_order_case_opened(): void
    {
        $this->assertLabel('unknown', null, 'order.case_opened', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Unknown with null payment_confirmed_at - other/unknown
    public function test_unknown_null_other_unknown(): void
    {
        $this->assertLabel('unknown', null, 'weird_status', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
        $this->assertLabel('unknown', null, null, 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Null fulfillment_status with not null payment_confirmed_at
    public function test_null_not_null_order_confirmed(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.confirmed', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_to_deliver(): void
    {
        $this->assertLabel(null, Carbon::now(), 'to_deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_to_deliver_space(): void
    {
        $this->assertLabel(null, Carbon::now(), 'to deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_delivering(): void
    {
        $this->assertLabel(null, Carbon::now(), 'delivering', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_order_delivery_status(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.delivery_status', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_order_api_delivery(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.api_delivery', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_not_null_awaiting_confirmation(): void
    {
        $this->assertLabel(null, Carbon::now(), 'awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_order_awaiting_confirmation(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_completed(): void
    {
        $this->assertLabel(null, Carbon::now(), 'completed', 'Completed (imported)', 'imported');
    }

    public function test_null_not_null_order_completed(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.completed', 'Completed (imported)', 'imported');
    }

    public function test_null_not_null_success(): void
    {
        $this->assertLabel(null, Carbon::now(), 'success', 'Completed (imported)', 'imported');
    }

    public function test_null_not_null_delivered(): void
    {
        $this->assertLabel(null, Carbon::now(), 'delivered', 'Completed (imported)', 'imported');
    }

    public function test_null_not_null_pending(): void
    {
        $this->assertLabel(null, Carbon::now(), 'pending', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_unpaid(): void
    {
        $this->assertLabel(null, Carbon::now(), 'unpaid', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_order_created(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.created', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_payment_not_received(): void
    {
        $this->assertLabel(null, Carbon::now(), 'payment_not_received', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_order_case_opened(): void
    {
        $this->assertLabel(null, Carbon::now(), 'order.case_opened', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_not_null_other_unknown(): void
    {
        $this->assertLabel(null, Carbon::now(), 'weird_status', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Null fulfillment_status with null payment_confirmed_at
    public function test_null_null_delivering(): void
    {
        $this->assertLabel(null, null, 'delivering', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_order_delivery_status(): void
    {
        $this->assertLabel(null, null, 'order.delivery_status', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_order_api_delivery(): void
    {
        $this->assertLabel(null, null, 'order.api_delivery', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_order_confirmed(): void
    {
        $this->assertLabel(null, null, 'order.confirmed', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_to_deliver(): void
    {
        $this->assertLabel(null, null, 'to_deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_to_deliver_space(): void
    {
        $this->assertLabel(null, null, 'to deliver', 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'warning');
    }

    public function test_null_null_awaiting_confirmation(): void
    {
        $this->assertLabel(null, null, 'awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_null_order_awaiting_confirmation(): void
    {
        $this->assertLabel(null, null, 'order.awaiting_confirmation', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_null_completed(): void
    {
        $this->assertLabel(null, null, 'completed', 'Completed (imported)', 'imported');
    }

    public function test_null_null_order_completed(): void
    {
        $this->assertLabel(null, null, 'order.completed', 'Completed (imported)', 'imported');
    }

    public function test_null_null_success(): void
    {
        $this->assertLabel(null, null, 'success', 'Completed (imported)', 'imported');
    }

    public function test_null_null_delivered(): void
    {
        $this->assertLabel(null, null, 'delivered', 'Completed (imported)', 'imported');
    }

    public function test_null_null_pending(): void
    {
        $this->assertLabel(null, null, 'pending', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_null_unpaid(): void
    {
        $this->assertLabel(null, null, 'unpaid', 'Awaiting payment', 'awaiting_payment');
    }

    public function test_null_null_order_created(): void
    {
        $this->assertLabel(null, null, 'order.created', 'Awaiting payment', 'awaiting_payment');
    }

    public function test_null_null_payment_not_received(): void
    {
        $this->assertLabel(null, null, 'payment_not_received', 'Awaiting payment', 'awaiting_payment');
    }

    public function test_null_null_order_case_opened(): void
    {
        $this->assertLabel(null, null, 'order.case_opened', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    public function test_null_null_other_unknown(): void
    {
        $this->assertLabel(null, null, 'weird_status', 'Not sure what state this order is in - open it and check on the marketplace', 'inconsistent');
    }

    // Critical test: unrecognised order_status on held/unknown with payment_confirmed_at never produces "Awaiting payment" or quiet label
    public function test_unrecognised_status_held_unknown_with_payment_confirmed_never_awaiting_payment(): void
    {
        // Held with payment_confirmed_at and unrecognised status
        $result = OrderDisplayLabel::label('held', Carbon::now(), 'completely_unknown_status');
        $this->assertSame('Held - not bought yet. Retry it, or push a code by hand', $result['label']);
        $this->assertSame('held', $result['type']);
        $this->assertNotEquals('Awaiting payment', $result['label']);
        $this->assertNotEquals('awaiting_payment', $result['type']);

        // Unknown with payment_confirmed_at and unrecognised status
        $result = OrderDisplayLabel::label('unknown', Carbon::now(), 'completely_unknown_status');
        $this->assertSame('Supplier may have charged - check their account and reconcile', $result['label']);
        $this->assertSame('reconciling', $result['type']);
        $this->assertNotEquals('Awaiting payment', $result['label']);
        $this->assertNotEquals('awaiting_payment', $result['type']);

        // Also test that it doesn't give quiet "Completed (imported)"
        $this->assertNotEquals('Completed (imported)', $result['label']);
        $this->assertNotEquals('imported', $result['type']);
    }
}