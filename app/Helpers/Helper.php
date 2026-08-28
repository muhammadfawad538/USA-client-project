<?php

namespace App\Helpers;

use Illuminate\Support\Str;

use App\Models\Brand;

class Helper
{
    /**
     * Brands to filter the catalogue by, taken from the catalogue itself.
     *
     * This used to read the `brands` table and return its ids. The multi-supplier
     * catalogue does not populate that table — it stores the brand as a slug on the
     * product — so `brand_id` is null on all 24,000 products and the filter offered
     * an empty list that would have matched nothing anyway.
     *
     * Derived from the products instead, so a brand exists in the filter exactly
     * when something in the catalogue carries it.
     */
    public static function brands(): array
    {
        return \App\Models\Product::query()
            ->whereNotNull('brand_slug')
            ->where('brand_slug', '!=', '')
            ->distinct()
            ->orderBy('brand_slug')
            ->pluck('brand_slug')
            ->map(fn ($slug) => [
                'label' => Str::title(str_replace('-', ' ', $slug)),
                'value' => $slug,
            ])
            ->all();
    }

    public static function g2gStatusConfig(string $status): array
    {
        $status = strtolower($status);

        $config = [
            'bg_color'     => '#f1f5f9',
            'text_color'   => '#64748b',
            'badge_class'  => 'badge-default',
            'badge_bg'     => '#f1f5f9',
            'status_color' => '#64748b',
        ];

        switch ($status) {
            case 'completed':
            case 'order.completed':
            case 'success':
            case 'delivered':
                $config = [
                    'bg_color'     => '#dcfce7',
                    'text_color'   => '#15803d',
                    'badge_class'  => 'badge-success',
                    'badge_bg'     => '#dcfce7',
                    'status_color' => '#15803d',
                ];
                break;

            case 'delivering':
            case 'order.delivery_status':
            case 'order.api_delivery':
                $config = [
                    'bg_color'     => '#e0f7fa',
                    'text_color'   => '#006064',
                    'badge_class'  => 'badge-info',
                    'badge_bg'     => '#e0f7fa',
                    'status_color' => '#006064',
                ];
                break;

            case 'unpaid':
            case 'order.created':
            case 'payment_not_received':
                $config = [
                    'bg_color'     => '#fff7ed',
                    'text_color'   => '#c2410c',
                    'badge_class'  => 'badge-warning',
                    'badge_bg'     => '#fff7ed',
                    'status_color' => '#c2410c',
                ];
                break;

            case 'awaiting_confirmation':
            case 'order.awaiting_confirmation':
                $config = [
                    'bg_color'     => '#fef9c3',
                    'text_color'   => '#a16207',
                    'badge_class'  => 'badge-warning',
                    'badge_bg'     => '#fef9c3',
                    'status_color' => '#a16207',
                ];
                break;

            case 'order.confirmed':
            case 'to_deliver':
            case 'to deliver':
                $config = [
                    'bg_color'     => '#dbeafe',
                    'text_color'   => '#1e40af',
                    'badge_class'  => 'badge-primary',
                    'badge_bg'     => '#dbeafe',
                    'status_color' => '#1e40af',
                ];
                break;

            case 'cancelled':
            case 'order.cancelled':
            case 'refunded':
            case 'order.refunded':
                $config = [
                    'bg_color'     => '#fee2e2',
                    'text_color'   => '#991b1b',
                    'badge_class'  => 'badge-danger',
                    'badge_bg'     => '#fee2e2',
                    'status_color' => '#991b1b',
                ];
                break;
                
            case 'order.case_opened':
                $config = [
                    'bg_color'     => '#f3e8ff',
                    'text_color'   => '#6b21a8',
                    'badge_class'  => 'badge-secondary',
                    'badge_bg'     => '#f3e8ff',
                    'status_color' => '#6b21a8',
                ];
                break;
        }

        $cleanStatus = str_replace('order.', '', $status);
        $config['display_name'] = ucwords(str_replace('_', ' ', $cleanStatus));

        return $config;
    }

    public static function relogradeStatusConfig(string $status): array
    {
        $status = strtolower(trim($status));

        $config = [
            'bg_color'     => '#f1f5f9',
            'text_color'   => '#64748b',
            'badge_class'  => 'badge-secondary',
            'badge_bg'     => '#f1f5f9',
            'status_color' => '#64748b',
            'icon'         => '<i class="bi bi-question-circle-fill me-1"></i>',
        ];

        switch ($status) {
            case 'finished':
            case 'completed':
            case 'success':
            case 'paid':
                $config = [
                    'bg_color'     => '#dcfce7',
                    'text_color'   => '#15803d',
                    'badge_class'  => 'badge-success',
                    'badge_bg'     => '#dcfce7',
                    'status_color' => '#15803d',
                    'icon'         => '<i class="bi bi-check-circle-fill me-1"></i>',
                ];
                break;

            case 'created':
            case 'pending':
            case 'awaiting confirmation':
            case 'awaiting_confirmation':
                $config = [
                    'bg_color'     => '#fff7ed',
                    'text_color'   => '#c2410c',
                    'badge_class'  => 'badge-warning',
                    'badge_bg'     => '#fff7ed',
                    'status_color' => '#c2410c',
                    'icon'         => '<i class="bi bi-hourglass-split me-1"></i>',
                ];
                break;

            case 'delivering':
            case 'processing':
                $config = [
                    'bg_color'     => '#e0f7fa',
                    'text_color'   => '#006064',
                    'badge_class'  => 'badge-info',
                    'badge_bg'     => '#e0f7fa',
                    'status_color' => '#006064',
                    'icon'         => '<i class="bi bi-gear-fill animate-spin me-1"></i>',
                ];
                break;

            case 'cancelled':
            case 'failed':
            case 'refunded':
                $config = [
                    'bg_color'     => '#fee2e2',
                    'text_color'   => '#991b1b',
                    'badge_class'  => 'badge-danger',
                    'badge_bg'     => '#fee2e2',
                    'status_color' => '#991b1b',
                    'icon'         => '<i class="bi bi-x-circle-fill me-1"></i>',
                ];
                break;
        }

        $cleanStatus = str_replace(['order.', '_'], ['', ' '], $status);
        $config['display_name'] = ucwords($cleanStatus);

        return $config;
    }

    public static function renderG2GBadge(string $status): string
    {
        $config = self::g2gStatusConfig($status);

        return '<span class="badge px-2.5 py-1.5 rounded-2 fw-bold" style="font-size:0.72rem; background-color: '.$config['bg_color'].'; color: '.$config['text_color'].';">'.e($config['display_name']).'</span>';
    }

    public static function g2gNotificationConfig(string $status, string $orderId, string $eventLabel, array $orderData = []): array
    {
        $status = strtolower($status);
        
        $statusConfig = self::g2gStatusConfig($status);
        $displayStatus = $statusConfig['display_name'] ?? ucfirst($eventLabel);

        $title = "G2G Order Updated 🔔";
        $message = "Order #{$orderId} status changed to {$displayStatus}.";
        $notificationType = "updated";

        switch ($status) {
            case 'unpaid':
            case 'order.created':
            case 'payment_not_received':
                $currency = strtoupper($orderData['checkout_currency'] ?? 'USD');
                $totalAmount = number_format(($orderData['amount'] ?? 0), 2);
                
                $title = "New G2G Order Placed! 🎉";
                $message = "Order #{$orderId} worth {$currency} {$totalAmount} has been successfully loaded into the dashboard.";
                $notificationType = "created";
                break;

            case 'awaiting_confirmation':
            case 'order.awaiting_confirmation':
                $title = "Awaiting Confirmation ⏳";
                $message = "Order #{$orderId} is now awaiting your confirmation.";
                $notificationType = "awaiting";
                break;

            case 'order.confirmed':
            case 'to_deliver':
            case 'to deliver':
                $title = "Order Confirmed / To Deliver 📦";
                $message = "Order #{$orderId} has been confirmed. Please proceed to deliver the items!";
                $notificationType = "confirmed";
                break;

            case 'delivering':
            case 'order.delivery_status':
            case 'order.api_delivery':
                $title = "Order Delivering 🚚";
                $message = "Order #{$orderId} is currently in the process of being delivered.";
                $notificationType = "delivering";
                break;

            case 'completed':
            case 'order.completed':
            case 'success':
            case 'delivered':
                $title = "Order Delivered successfully! 🎉";
                $message = "Great news! Order #{$orderId} has been fully delivered and completed.";
                $notificationType = "completed";
                break;

            case 'cancelled':
            case 'order.cancelled':
                $title = "Order Cancelled ❌";
                $message = "Alert: Order #{$orderId} has been cancelled by the system or user.";
                $notificationType = "cancelled";
                break;

            case 'refunded':
            case 'order.refunded':
                $title = "Order Refunded ⚠️";
                $message = "Notice: Order #{$orderId} has been refunded.";
                $notificationType = "refunded";
                break;

            case 'order.case_opened':
                $title = "Dispute Case Opened 🚨";
                $message = "Urgent: A dispute case has been opened for Order #{$orderId}!";
                $notificationType = "dispute";
                break;
        }

        return [
            'type'     => $notificationType,
            'title'    => $title,
            'message'  => $message,
            'order_id' => $orderId
        ];
    }
}