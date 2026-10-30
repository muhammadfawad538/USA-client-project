<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\G2GStore; 
use App\Models\SupplierBalanceRecord;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\MarketplaceOrder;
use App\Models\G2GOffer;
use App\Models\Order;
use App\Services\RelogradeService;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\OverdueService;
use Throwable;

class DashboardController extends Controller
{
    protected RelogradeService $relogradeService;

    public function __construct(RelogradeService $relogradeService)
    {
        $this->relogradeService = $relogradeService;
    }

    public function index(OverdueService $overdueService)
    {
        $store = G2GStore::first();

        /*
         * Suppliers that are actually connected, from the registry.
         *
         * This counted rows in the legacy `suppliers` table, which the
         * multi-supplier work never populates — so the dashboard reported zero
         * suppliers while four were connected and importing. The registry is the
         * only thing that knows what is really wired up.
         */
        $totalSuppliers = count(app(\App\Services\Suppliers\SupplierRegistry::class)->configured());

        $totalProducts = Product::count();
        $totalG2GOrders = MarketplaceOrder::count();
        $totalG2GOffers = G2GOffer::count();
        $totalRelogradeOrders = Order::count();

        // Per marketplace rather than one total: the client's whole model is that
        // G2G and G2A are enabled independently, so a combined figure would hide
        // the thing he is deciding about.
        $listingsByMarketplace = \App\Models\MarketplaceListing::query()
            ->where('is_enabled', true)
            ->selectRaw('marketplace, COUNT(*) as total')
            ->groupBy('marketplace')
            ->pluck('total', 'marketplace')
            ->all();

        // Products nobody currently supplies. Worth surfacing: they cannot be sold,
        // and a catalogue that quietly contains them overstates what is sellable.
        $unsourcedProducts = Product::whereDoesntHave('supplierOffers',
            fn ($q) => $q->where('stock_available', true)->where('is_paused', false)
        )->count();

        $openAlerts = \App\Models\AdminAlert::active()->count();

        $chartStats = $this->getSyncActivityStats();

        // Overdue and needs checking counts
        $overdueCounts = $overdueService->countOverdueAndNeedsChecking();

        return view('admin.dashboard', compact(
            'store',
            'totalSuppliers',
            'totalProducts',
            'totalG2GOrders',
            'totalG2GOffers',
            'totalRelogradeOrders',
            'listingsByMarketplace',
            'unsourcedProducts',
            'openAlerts',
            'chartStats',
            'overdueCounts'
        ));
    }

    /**
     * Extract a month or day number from a date column, whichever database is behind us.
     *
     * MONTH() and DAY() are MySQL functions and do not exist in SQLite, so every
     * query using them threw there. Production runs MariaDB, so this never showed
     * up in use — it showed up as the dashboard being the one screen that could not
     * be covered by a test, which is how a 500 on it would have reached the client.
     */
    private function datePart(string $part, string $column): string
    {
        $sqlite = \DB::connection()->getDriverName() === 'sqlite';

        return $sqlite
            ? "CAST(strftime('%".($part === 'MONTH' ? 'm' : 'd')."', {$column}) AS INTEGER)"
            : "{$part}({$column})";
    }

    private function getSyncActivityStats()
    {
        $currentYear = Carbon::now()->year;

        // Single-quoted on purpose. Double quotes denote an identifier in standard
        // SQL, so "finished" was only read as a string by MySQL's leniency.
        $orderStats = Order::selectRaw($this->datePart('MONTH', 'provider_created_at').' as month,
                SUM(CASE WHEN order_status = \'finished\' THEN 1 ELSE 0 END) as success_count,
                SUM(CASE WHEN order_status != \'finished\' THEN 1 ELSE 0 END) as fail_count
            ')
            ->whereYear('provider_created_at', $currentYear)
            ->groupBy('month')
            ->get();

        $successChartData = array_fill(0, 12, 0);
        $failChartData = array_fill(0, 12, 0);
        
        $totalSuccessful = 0;
        $totalFailed = 0;

        foreach ($orderStats as $stat) {
            $monthIndex = $stat->month - 1; 
            $successChartData[$monthIndex] = (int) $stat->success_count;
            $failChartData[$monthIndex] = -abs((int) $stat->fail_count); 
            $totalSuccessful += $stat->success_count;
            $totalFailed += $stat->fail_count;
        }

        return [
            'successData' => $successChartData,
            'failData' => $failChartData,
            'totalSuccessful' => $totalSuccessful,
            'totalFailed' => $totalFailed
        ];
    }

    public function filterChartData(Request $request)
    {
        $filter = $request->input('filter', 'year');
        $now = Carbon::now();
        
        $query = Order::query();
        $prevQuery = Order::query(); 

        if ($filter === 'today') {
            $query->whereDate('provider_created_at', Carbon::today());
            $prevQuery->whereDate('provider_created_at', Carbon::yesterday());
            
            $groupBy = 'HOUR(provider_created_at)';
            $labels = array_map(fn($h) => $h.':00', range(0, 23));
            $arrayPad = 24;
        } elseif ($filter === 'week') {
            $query->whereBetween('provider_created_at', [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()]);
            $prevQuery->whereBetween('provider_created_at', [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()]);
            
            $groupBy = 'DAYOFWEEK(provider_created_at)'; 
            $labels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            $arrayPad = 7;
        } elseif ($filter === 'month') {
            $query->whereYear('provider_created_at', $now->year)->whereMonth('provider_created_at', $now->month);
            $prevQuery->whereYear('provider_created_at', $now->copy()->subMonth()->year)->whereMonth('provider_created_at', $now->copy()->subMonth()->month);
            
            $groupBy = $this->datePart('DAY', 'provider_created_at');
            $daysInMonth = $now->daysInMonth;
            $labels = range(1, $daysInMonth);
            $arrayPad = $daysInMonth;
        } else {
            $query->whereYear('provider_created_at', $now->year);
            $prevQuery->whereYear('provider_created_at', $now->copy()->subYear()->year);
            
            $groupBy = $this->datePart('MONTH', 'provider_created_at');
            $labels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $arrayPad = 12;
        }

        $stats = $query->selectRaw("
            $groupBy as time_key,
            SUM(CASE WHEN order_status IN ('Completed', 'finished') THEN 1 ELSE 0 END) as success_count,
            SUM(CASE WHEN order_status NOT IN ('Completed', 'finished') THEN 1 ELSE 0 END) as fail_count
        ")->groupBy('time_key')->get();

        $prevStats = $prevQuery->selectRaw("
            SUM(CASE WHEN order_status IN ('Completed', 'finished') THEN 1 ELSE 0 END) as prev_success,
            SUM(CASE WHEN order_status NOT IN ('Completed', 'finished') THEN 1 ELSE 0 END) as prev_fail
        ")->first();

        $successChartData = array_fill(0, $arrayPad, 0);
        $failChartData = array_fill(0, $arrayPad, 0);
        $totalSuccess = 0;
        $totalFail = 0;

        foreach ($stats as $stat) {
            $index = 0;
            if ($filter === 'today') {
                $index = $stat->time_key; 
            } elseif ($filter === 'week') {
                $index = $stat->time_key - 2; 
                if ($index < 0) $index = 6; 
            } else {
                $index = $stat->time_key - 1; 
            }

            if (isset($successChartData[$index])) {
                $successChartData[$index] = (int) $stat->success_count;
                $failChartData[$index] = -abs((int) $stat->fail_count);
            }

            $totalSuccess += $stat->success_count;
            $totalFail += $stat->fail_count;
        }

        $prevSuccessCount = $prevStats->prev_success ?? 0;
        $prevFailCount = $prevStats->prev_fail ?? 0;

        $successTrend = $this->calculateTrend($totalSuccess, $prevSuccessCount);
        $failTrend = $this->calculateTrend($totalFail, $prevFailCount);

        return response()->json([
            'labels' => $labels,
            'successData' => $successChartData,
            'failData' => $failChartData,
            'totalSuccessful' => number_format($totalSuccess),
            'totalFailed' => number_format($totalFail),
            'successTrend' => $successTrend,
            'failTrend' => $failTrend
        ]);
    }

    private function calculateTrend($current, $previous) {
        if ($previous > 0) {
            return round((($current - $previous) / $previous) * 100);
        }
        return $current > 0 ? 100 : 0;
    }
    
    /**
     * Refresh the wallet figures the dashboard panel shows.
     *
     * Went through the legacy Relograde service, which authenticates separately from
     * everything else and had stopped: a 401 logged on every dashboard load, a 502
     * in the browser console, and it wrote to `relograde_balances`, a table the panel
     * stopped reading when it was rebuilt to show every supplier. So it failed
     * loudly and, when it worked, updated nothing anyone could see.
     *
     * Now it goes through the same connectors as the hourly check and writes the same
     * table the panel reads, which also means credentials rotated on the settings
     * screen take effect here like everywhere else.
     */
    public function getLiveBalance(SupplierRegistry $registry): JsonResponse
    {
        $wallets = [];
        $failed  = [];

        foreach ($registry->configured() as $connector) {
            try {
                foreach ($connector->checkBalance() as $balance) {
                    SupplierBalanceRecord::updateOrCreate(
                        ['supplier_key' => $connector->key(), 'currency' => strtoupper($balance->currency)],
                        [
                            'amount'     => $balance->amount,
                            'is_sandbox' => $balance->sandbox ?? false,
                            'checked_at' => now(),
                        ]
                    );

                    $wallets[] = [
                        'supplier' => $connector->key(),
                        'currency' => strtoupper($balance->currency),
                        'amount'   => $balance->amount,
                        'sandbox'  => $balance->sandbox ?? false,
                    ];
                }
            } catch (Throwable $e) {
                // One supplier being unreachable is not a failed refresh. The others
                // are still worth reading, and the panel says which are connected.
                $failed[] = $connector->key();
                Log::warning('[DASHBOARD] Could not read a balance.', [
                    'supplier' => $connector->key(),
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success'     => $wallets !== [],
            'data'        => $wallets,
            'unreachable' => $failed,
        ]);
    }
}