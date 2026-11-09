<?php

namespace App\Helpers;

use Carbon\Carbon;

class OrderDisplayLabel
{
    /**
     * Get the display label and type for an order based on fulfillment status,
     * payment confirmation time, and marketplace order status.
     *
     * @param  string|null  $fulfillmentStatus  One of: purchased, claimed, held, unknown, or null
     * @param  Carbon|null  $paymentConfirmedAt  When the marketplace confirmed payment, or null
     * @param  string|null  $orderStatus  The raw order_status from the marketplace
     * @param  string  $marketplace  'g2g' or 'g2a' (affects status normalisation)
     * @return array{label: string, type: string}
     *         type: purchased|in_progress|held|warning|imported|reconciling|inconsistent|awaiting_payment|cancelled
     */
    public static function label(
        ?string $fulfillmentStatus,
        ?Carbon $paymentConfirmedAt,
        ?string $orderStatus,
        string $marketplace = 'g2g'
    ): array {
        // Normalise inputs
        $fulfillmentStatus = $fulfillmentStatus ? strtolower(trim($fulfillmentStatus)) : null;
        $orderStatus = $orderStatus ? strtolower(trim($orderStatus)) : null;

        // Purchased and claimed are decided first, regardless of other fields
        if ($fulfillmentStatus === 'purchased') {
            return ['label' => 'Purchased', 'type' => 'purchased'];
        }

        if ($fulfillmentStatus === 'claimed') {
            return ['label' => 'In progress', 'type' => 'in_progress'];
        }

        // Cancelled/refunded rows take precedence for every fulfillment_status
        if ($orderStatus !== null && self::isCancelledOrRefunded($orderStatus)) {
            return [
                'label' => 'Cancelled or refunded - nothing to do',
                'type' => 'cancelled',
            ];
        }

        // Held orders
        if ($fulfillmentStatus === 'held') {
            if ($paymentConfirmedAt !== null) {
                return ['label' => 'Held - not bought yet. Retry it, or push a code by hand', 'type' => 'held'];
            }

            // payment_confirmed_at is null - check order_status
            if ($orderStatus !== null) {
                if (self::isDeliveringStatus($orderStatus)) {
                    return ['label' => 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'type' => 'warning'];
                }
                if (self::isCompletedStatus($orderStatus)) {
                    return ['label' => 'Marketplace shows completed - check whether it was fulfilled', 'type' => 'warning'];
                }
                if (self::isToDeliverStatus($orderStatus)) {
                    return ['label' => 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'type' => 'warning'];
                }
                if (self::isUnpaidStatus($orderStatus)) {
                    return ['label' => 'Held, but the marketplace shows it unpaid - check the order', 'type' => 'inconsistent'];
                }
                if (self::isAwaitingConfirmationStatus($orderStatus) || $orderStatus === 'order.confirmed') {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
                if ($orderStatus === 'pending') {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
            }

            return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
        }

        // Unknown orders
        if ($fulfillmentStatus === 'unknown') {
            if ($paymentConfirmedAt !== null) {
                return ['label' => 'Supplier may have charged - check their account and reconcile', 'type' => 'reconciling'];
            }

            // payment_confirmed_at is null - check order_status
            if ($orderStatus !== null) {
                if (self::isDeliveringStatus($orderStatus)) {
                    return ['label' => 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'type' => 'warning'];
                }
                if (self::isCompletedStatus($orderStatus)) {
                    return ['label' => 'Marketplace shows completed - reconcile supplier charge', 'type' => 'warning'];
                }
                if (self::isToDeliverStatus($orderStatus)) {
                    return ['label' => 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'type' => 'warning'];
                }
                if (self::isUnpaidStatus($orderStatus)) {
                    return ['label' => 'Needs reconciling, but the marketplace shows it unpaid - check the order', 'type' => 'inconsistent'];
                }
                if (self::isAwaitingConfirmationStatus($orderStatus) || $orderStatus === 'order.confirmed') {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
                if ($orderStatus === 'pending') {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
            }

            return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
        }

        // fulfillment_status is null (not started)
        if ($fulfillmentStatus === null) {
            if ($orderStatus !== null) {
                if (self::isCancelledOrRefunded($orderStatus)) {
                    return [
                        'label' => 'Cancelled or refunded - nothing to do',
                        'type' => 'cancelled',
                    ];
                }
                // awaiting_confirmation should be "Status unclear" regardless of payment_confirmed_at
                if (self::isAwaitingConfirmationStatus($orderStatus)) {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
                if (self::isDeliveringStatus($orderStatus) || $orderStatus === 'order.confirmed' || self::isToDeliverStatus($orderStatus)) {
                    return ['label' => 'Paid on the marketplace, but payment was never confirmed here - open it to check', 'type' => 'warning'];
                }
                if (self::isCompletedStatus($orderStatus)) {
                    return ['label' => 'Completed (imported)', 'type' => 'imported'];
                }
                // payment_confirmed_at is not null
                if ($paymentConfirmedAt !== null) {
                    if ($orderStatus === 'pending' || self::isUnpaidStatus($orderStatus)) {
                        return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                    }
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
                // payment_confirmed_at is null
                if (self::isUnpaidStatus($orderStatus)) {
                    return ['label' => 'Awaiting payment', 'type' => 'awaiting_payment'];
                }
                if ($orderStatus === 'pending') {
                    return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
                }
            }

            return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
        }

        // Fallback for any other fulfillment_status
        return ['label' => 'Not sure what state this order is in - open it and check on the marketplace', 'type' => 'inconsistent'];
    }

    private static function isCancelledOrRefunded(string $status): bool
    {
        $cancelledRefunded = [
            'cancelled',
            'order.cancelled',
            'refunded',
            'order.refunded',
        ];
        return in_array($status, $cancelledRefunded, true);
    }

    private static function isDeliveringStatus(string $status): bool
    {
        $delivering = [
            'delivering',
            'order.delivery_status',
            'order.api_delivery',
        ];
        return in_array($status, $delivering, true);
    }

    private static function isCompletedStatus(string $status): bool
    {
        $completed = [
            'completed',
            'order.completed',
            'success',
            'delivered',
        ];
        return in_array($status, $completed, true);
    }

    private static function isToDeliverStatus(string $status): bool
    {
        return in_array($status, ['to_deliver', 'to deliver'], true);
    }

    private static function isUnpaidStatus(string $status): bool
    {
        return in_array($status, ['unpaid', 'order.created', 'payment_not_received'], true);
    }

    private static function isAwaitingConfirmationStatus(string $status): bool
    {
        return in_array($status, ['awaiting_confirmation', 'order.awaiting_confirmation'], true);
    }
}