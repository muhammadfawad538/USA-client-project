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
}