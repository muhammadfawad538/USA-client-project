<?php

namespace App\Services;

use App\Models\MarketplaceOrder;
use App\Helpers\OrderDisplayLabel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class OverdueService
{
    protected $overdueAfterMinutes;
    protected $stuckClaimAfterMinutes;

    public function __construct()
    {
        $this->overdueAfterMinutes = config('services.fulfilment.overdue_after_minutes', 30);
        $this->stuckClaimAfterMinutes = config('services.fulfilment.stuck_claim_after_minutes', 30);
    }

    public function countOverdueAndNeedsChecking(): array
    {
        $overdueCount = 0;
        $needsCheckingCount = 0;
        $stuckClaimsCount = 0;

        // Query excludes purchased, cancelled, and refunded orders
        // Also handle null fulfillment_status (NOT IN doesn't match NULL in SQL)
        // And exclude finished orders at SQL level:
        // - Always exclude cancelled/refunded order_status (but keep NULL order_status)
        // - When fulfillment_status IS NULL, also exclude completed/delivered order_status (but keep NULL order_status)
        $orders = DB::table('marketplace_orders')
            ->select([
                'id',
                'marketplace',
                'fulfillment_status',
                'payment_confirmed_at',
                'order_status',
                'fulfillment_held_at',
                'api_created_at',
                'fulfillment_claimed_at',
            ])
            ->where(function ($query) {
                $query->whereNotIn('fulfillment_status', ['purchased', 'cancelled', 'refunded'])
                      ->orWhereNull('fulfillment_status');
            })
            // Always exclude cancelled/refunded at order_status level (but keep NULL order_status)
            ->where(function ($query) {
                $query->whereNotIn('order_status', ['cancelled', 'order.cancelled', 'refunded', 'order.refunded'])
                      ->orWhereNull('order_status');
            })
            // When fulfillment_status IS NULL, exclude completed/delivered order_status (but keep NULL order_status)
            ->where(function ($query) {
                $query->whereNotNull('fulfillment_status')
                      ->orWhere(function ($q) {
                          $q->whereNotIn('order_status', ['completed', 'order.completed', 'success', 'delivered'])
                            ->orWhereNull('order_status');
                      });
            })
            ->get();

        foreach ($orders as $order) {
            if ($this->isStuckClaim($order)) {
                $stuckClaimsCount++;
                continue;
            }

            if ($this->isNeverCounted($order)) {
                continue;
            }

            if ($this->isOverdue($order)) {
                $overdueCount++;
            } else {
                $needsCheckingCount++;
            }
        }

        return [
            'overdue' => $overdueCount,
            'needs_checking' => $needsCheckingCount,
            'stuck_claims' => $stuckClaimsCount,
        ];
    }

    private function classifyOrder(object $order): string
    {
        return OrderDisplayLabel::label(
            $order->fulfillment_status,
            $order->payment_confirmed_at ? Carbon::parse($order->payment_confirmed_at) : null,
            $order->order_status,
            $order->marketplace ?? 'g2g'
        )['type'];
    }

    private function parseCarbon(?string $date): ?Carbon
    {
        return $date ? Carbon::parse($date) : null;
    }

    private function isNeverCounted(object $order): bool
    {
        $type = $this->classifyOrder($order);

        return in_array($type, ['awaiting_payment', 'cancelled', 'purchased', 'imported'], true);
    }

    private function isStuckClaim(object $order): bool
    {
        if (!isset($order->fulfillment_status) || $order->fulfillment_status !== 'claimed') {
            return false;
        }

        if (!isset($order->fulfillment_claimed_at) || $order->fulfillment_claimed_at === null) {
            return true;
        }

        $claimedAt = Carbon::parse($order->fulfillment_claimed_at);
        $diff = $claimedAt->diffInMinutes(now(), false);
        return $diff >= $this->stuckClaimAfterMinutes;
    }

    private function isOverdue(object $order): bool
    {
        // Unknown orders always count as overdue (per plan: "every order with fulfillment_status 'unknown' counts as overdue... whatever payment_confirmed_at or order_status is")
        if (isset($order->fulfillment_status) && $order->fulfillment_status === 'unknown') {
            return true;
        }

        // Held orders always count as overdue (per plan: "every held order counts as overdue")
        if (isset($order->fulfillment_status) && $order->fulfillment_status === 'held') {
            return true;
        }

        $type = $this->classifyOrder($order);

        // Overdue types: reconciling, warning
        if (in_array($type, ['reconciling', 'warning'], true)) {
            $startTime = $this->getStartTime($order);
            if ($startTime === null) {
                return true; // "start time unknown" counts as overdue
            }
            $diff = $startTime->diffInMinutes(now(), false);
            return $diff >= $this->overdueAfterMinutes;
        }

        return false;
    }

    /**
     * Public wrapper for isOverdue to allow external callers.
     */
    public function isOverduePublic(MarketplaceOrder $order): bool
    {
        return $this->isOverdue($order);
    }

    private function getStartTime(object $order): ?Carbon
    {
        if ($order->fulfillment_held_at) {
            return $this->parseCarbon($order->fulfillment_held_at);
        }
        if ($order->api_created_at) {
            return $this->parseCarbon($order->api_created_at);
        }
        return null;
    }

    private function isUnrecognisedStatus(string $status): bool
    {
        // Known unrecognised statuses from OrderDisplayLabelTest
        $unrecognised = [
            'to_deliver',
            'to deliver',
            'awaiting_confirmation',
            'order.awaiting_confirmation',
            'pending',
            'order.pending',
            'unpaid',
            'order.created',
            'payment_not_received',
            'order.awaiting_confirmation',
            'order.confirmed',
            'order.case_opened',
            'weird_status',
        ];
        return in_array($status, $unrecognised, true);
    }

    public function getOverdueLabel(MarketplaceOrder $order): string
    {
        if ($order->fulfillment_status === 'unknown') {
            if ($order->fulfillment_held_at === null) {
                return 'Overdue (start time unknown)';
            }
            return 'Overdue - waiting ' . Carbon::parse($order->fulfillment_held_at)->diffForHumans() . ' ago';
        }

        if ($order->fulfillment_status === 'held') {
            if ($order->fulfillment_held_at === null) {
                return 'Overdue (start time unknown)';
            }
            return 'Overdue - waiting ' . Carbon::parse($order->fulfillment_held_at)->diffForHumans() . ' ago';
        }

        // Warning
        if ($order->api_created_at === null) {
            return 'Overdue (start time unknown)';
        }
        return 'Overdue - waiting ' . Carbon::parse($order->api_created_at)->diffForHumans() . ' ago';
    }

    public function getStuckClaimLabel(MarketplaceOrder $order): string
    {
        if ($order->fulfillment_claimed_at === null) {
            return 'Purchase started but never finished (start time unknown) - check supplier before retrying';
        }
        return 'Purchase started but never finished - check supplier before retrying';
    }
}