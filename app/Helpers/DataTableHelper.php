<?php

namespace App\Helpers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Carbon\Carbon;

class DataTableHelper
{
    public static function applyDateFilter(Builder $query, Request $request, $column = 'created_at')
    {
        $startDate = $request->start_date;
        $endDate   = $request->end_date;

        if (!empty($startDate)) {
            $query->whereDate($column, '>=', Carbon::parse($startDate)->format('Y-m-d'));
        }

        if (!empty($endDate)) {
            $query->whereDate($column, '<=', Carbon::parse($endDate)->format('Y-m-d'));
        }

        return $query;
    }
    public static function formatDateTime($date)
    {
        if (!$date) {
            return '-';
        }

        return Carbon::parse($date)
            ->timezone(config('app.timezone'))
            ->format('d M Y h:i A');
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

    public static function formatCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        return match ($currency) {
            'EUR'   => '€',
            'USD'   => '$',
            'GBP'   => '£',
            'MYR'   => 'RM',
            'CAD'   => 'C$',
            default => $currency . ' '
        };
    }

    /**
     * Get display config for a fulfillment hold code.
     *
     * @return array{label: string, color: string, next_step: string}
     */
    public static function fulfillmentHoldConfig(string $code, string $fulfillmentStatus): array
    {
        $isUnknown = $fulfillmentStatus === 'unknown';

        $config = match ($code) {
            'MAPPING_MISSING'       => ['label' => 'No Mapping',       'color' => 'amber'],
            'MAPPING_AMBIGUOUS'     => ['label' => 'Ambiguous Mapping', 'color' => 'amber'],
            'PRODUCT_DELETED'       => ['label' => 'Product Deleted',   'color' => 'red'],
            'NO_SUPPLIER_SLUG'      => ['label' => 'No Supplier SKU',   'color' => 'red'],
            'DENOMINATION_MISMATCH' => ['label' => 'Denomination Mismatch', 'color' => 'amber'],
            'QUANTITY_OVER_CAP'     => ['label' => 'Qty Over Auto Cap', 'color' => 'amber'],
            'BELOW_COST'            => ['label' => 'Below Cost',        'color' => 'red'],
            'CURRENCY_UNRESOLVED'   => ['label' => 'Currency Unknown',  'color' => 'amber'],
            'ALL_SUPPLIERS_REFUSED' => ['label' => 'All Suppliers Refused', 'color' => 'red'],
            'SUPPLIER_SILENCE'      => ['label' => 'Supplier Silent',   'color' => 'red'],
            'UNKNOWN'               => ['label' => 'Unknown',           'color' => 'gray'],
            'INSUFFICIENT_STOCK'    => ['label' => 'Insufficient Stock', 'color' => 'amber'],
            'QUANTITY_MISMATCH'     => ['label' => 'Quantity Mismatch', 'color' => 'amber'],
            default                 => ['label' => 'Unknown',           'color' => 'gray'],
        };

        // Next-step text: never suggest retry for 'unknown' status orders, or for non-held statuses
        $isHeld = $fulfillmentStatus === 'held';
        $isUnknownStatus = $fulfillmentStatus === 'unknown';

        if ($isUnknownStatus) {
            $nextStep = match ($code) {
                'SUPPLIER_SILENCE' => 'Check supplier account first — do not retry. Reconcile instead.',
                'UNKNOWN'          => 'Reason not recognised. Check the full error and the supplier account before doing anything. Do not retry until you know whether the supplier charged.',
                default            => 'Order needs reconciliation. Check the supplier account before doing anything. Do not retry until you know whether the supplier charged.',
            };
        } elseif ($isHeld) {
            $nextStep = match ($code) {
                'MAPPING_MISSING'       => 'Fix the product mapping, then retry.',
                'MAPPING_AMBIGUOUS'     => 'Disambiguate the offer, then retry.',
                'PRODUCT_DELETED'       => 'Restore or remap the product, then retry.',
                'NO_SUPPLIER_SLUG'      => 'Add a supplier offer, then retry.',
                'DENOMINATION_MISMATCH' => 'Update listing or product to match, then retry.',
                'QUANTITY_OVER_CAP'     => 'Check the quantity is genuine. If it is, buy manually or ask Awais about the cap.',
                'BELOW_COST'            => 'Check the price and supplier cost. Only retry if you accept this margin.',
                'CURRENCY_UNRESOLVED'   => 'The marketplace did not state a currency. Check the order on the marketplace and ask Awais before retrying.',
                'ALL_SUPPLIERS_REFUSED' => 'Check supplier stock/offers, then retry.',
                'SUPPLIER_SILENCE'      => 'Check supplier account first — do not retry. Reconcile instead.',
                'UNKNOWN'               => 'Reason not recognised. Check the full error and the supplier account before doing anything. Do not retry until you know whether the supplier charged.',
                'INSUFFICIENT_STOCK'    => 'Retry once stock returns.',
                'QUANTITY_MISMATCH'     => 'Reconcile with supplier — verify they delivered the exact quantity ordered. Do not retry until resolved.',
                default                 => 'Investigate the error, then retry.',
            };
        } else {
            // Not held/unknown - no retry advice (e.g., purchased, claimed, not started)
            $nextStep = match ($code) {
                'SUPPLIER_SILENCE' => 'Check supplier account first — do not retry. Reconcile instead.',
                'UNKNOWN'          => 'Reason not recognised. Check the full error and the supplier account before doing anything. Do not retry until you know whether the supplier charged.',
                default            => 'Order is not held. No action needed.',
            };
        }

        return [
            'label'     => $config['label'],
            'color'     => $config['color'],
            'next_step' => $nextStep,
        ];
    }
}