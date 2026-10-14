<?php

namespace App\Providers;

use App\Services\Suppliers\Connectors\ReloadlyConnector;
use App\Services\Suppliers\Connectors\KeybinConnector;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Connectors\ZenditConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Connectors available to the system.
     *
     * The remaining suppliers from the plan — Zendit and Keybin — get added
     * here as each is written. Registering one is the only wiring step: the
     * registry hands out whatever is configured, and the sync and routing
     * layers iterate that rather than naming suppliers.
     *
     * CodesWholesale was removed at the client's request (never connected --
     * its sandbox had no client registered and its live account was blocked
     * at their end). Removing its entry here is the only wiring step needed
     * to detach it; nothing else names suppliers individually.
     *
     * @var array<int, class-string<\App\Services\Suppliers\Contracts\SupplierConnector>>
     */
    private const SUPPLIER_CONNECTORS = [
        RelogradeConnector::class,
        ReloadlyConnector::class,
        ZenditConnector::class,
        KeybinConnector::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * Telescope, only where it belongs.
         *
         * It is a development dependency, so registering it unconditionally made
         * `composer install --no-dev` fatal and forced every deployment to install
         * dev packages. That is how a request, exception and database-query
         * inspector ended up reachable on the live site.
         *
         * Both conditions matter: the class check keeps a no-dev install booting,
         * and the environment check keeps it off anything customer-facing even when
         * the package is present.
         */
        if (! $this->app->environment('production', 'staging')
            && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(\App\Providers\TelescopeServiceProvider::class);
        }

        $this->app->singleton(SupplierRegistry::class, function ($app) {
            return new SupplierRegistry(
                array_map(fn (string $connector) => $app->make($connector), self::SUPPLIER_CONNECTORS)
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * Running promotions, shared with the storefront layout.
         *
         * A composer rather than a line in every controller: a banner that appears on
         * five pages and is forgotten on the sixth is the sort of thing nobody notices
         * until the client does.
         */
        \Illuminate\Support\Facades\View::composer('storefront.layout', function ($view) {
            $view->with('promotions', \App\Models\Promotion::running()
                ->orderByDesc('starts_at')
                ->limit(2)
                ->get());

            /*
             * The rotating banner across the top of the shop.
             *
             * Shared here rather than fetched per controller for the same reason as
             * the promotions above: seven controllers render this layout and one of
             * them would eventually be missed.
             */
            $view->with('topBanners', \App\Models\StoreBanner::running()
                ->for(\App\Models\StoreBanner::PLACEMENT_TOP)
                ->limit(6)
                ->get());

            /*
             * The language selector's own state. Same reasoning as the two above:
             * every controller that renders this layout needs it, so it lives here
             * once rather than in eight separate `shared()`/`chrome()` methods.
             */
            $visitor = app(\App\Services\Storefront\StorefrontVisitor::class);

            $view->with('availableLocales', $visitor->availableLocales());
            $view->with('activeLocale', $visitor->locale());
            $view->with('isRtl', $visitor->isRtl());
        });

        /*
         * One pagination style across the admin.
         *
         * Laravel defaults to the Tailwind paginator, which is why the listings
         * screen looked nothing like the DataTables modules and used oversized
         * arrows. Bootstrap's markup is what the admin stylesheet already targets,
         * so pointing the paginator at it makes both look the same without a
         * per-screen override.
         */
        Paginator::useBootstrapFive();
    }
}
