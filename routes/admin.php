<?php

use App\Http\Controllers\Admin\AlertsController;
use App\Http\Controllers\Admin\BrandsController;
use App\Http\Controllers\Admin\BundlesController;
use App\Http\Controllers\Admin\ChangePasswordController;
use App\Http\Controllers\Admin\CustomerLedgersController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\G2GListingController;
use App\Http\Controllers\Admin\G2GOfferController;
use App\Http\Controllers\Admin\G2GOrdersController;
use App\Http\Controllers\Admin\G2GServicesController;
use App\Http\Controllers\Admin\MarkupRuleController;
use App\Http\Controllers\Admin\InvoicesController;
use App\Http\Controllers\Admin\MarketplaceListingsController;
use App\Http\Controllers\Admin\MatchReviewController;
use App\Http\Controllers\Admin\OrdersController;
use App\Http\Controllers\Admin\ProductsController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SubscriptionsController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\SupplierStatusController;
use App\Http\Controllers\Admin\SyncLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\TwoFactorController;
use Illuminate\Support\Facades\Route;

// Read via config(), not env(): env() returns null once config is cached.
$secretPrefix = config('admin.prefix');

Route::middleware(['guest'])
    ->prefix($secretPrefix)
    ->group(function () {
        Route::get('central-vault-login', [AuthenticatedSessionController::class, 'create'])->name('admin.login');
        Route::post('central-vault-login', [AuthenticatedSessionController::class, 'store']);
    });

/*
 * The support queue.
 *
 * Outside the 'trading' restriction on purpose: this is the one area a support
 * account may reach. Everything else in the panel sits behind it.
 */
Route::middleware(['auth', 'admin', 'readonly', 'preview'])
    ->prefix($secretPrefix)
    ->name('admin.')
    ->group(function () {
        Route::controller(\App\Http\Controllers\Admin\SupportQueueController::class)
            ->prefix('support')
            ->group(function () {
                Route::get('/', 'index')->name('support.index');
                Route::get('{reference}', 'show')->name('support.show');
                Route::post('{reference}/reply', 'reply')->name('support.reply');
                Route::post('{reference}/assign', 'assign')->name('support.assign');
            });

        /*
         * What customers asked for and we did not carry.
         *
         * Grouped with support rather than trading: it is somebody reading messages
         * from customers, which is exactly what a support account is for, and it
         * gives away nothing about suppliers or pricing.
         */
        /*
         * Rotating banners. Grouped with the other things a non-technical person
         * edits, and outside the trading restriction because it reveals nothing
         * about suppliers or margins.
         */
        Route::controller(\App\Http\Controllers\Admin\StoreBannersController::class)
            ->prefix('banners')
            ->group(function () {
                Route::get('/', 'index')->name('banners.index');
                Route::post('/', 'store')->name('banners.store');
                Route::put('{banner}', 'update')->name('banners.update');
                Route::delete('{banner}', 'destroy')->name('banners.destroy');
            });

        Route::controller(\App\Http\Controllers\Admin\ProductRequestsController::class)
            ->prefix('product-requests')
            ->group(function () {
                Route::get('/', 'index')->name('product-requests.index');
                Route::post('{productRequest}', 'update')->name('product-requests.update');
            });
    });

Route::middleware(['auth', 'admin', 'readonly', 'datatable'])
    ->prefix($secretPrefix)
    ->name('admin.')
    ->group(function () {
        Route::get('2fa-verify', [TwoFactorController::class, 'showVerifyForm'])->name('2fa.verify');
        Route::post('2fa-verify', [TwoFactorController::class, 'verify']);
        Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
        Route::post('2fa/cancel', function () {
            auth()->logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();
            return redirect()->route('admin.login')->with('info', 'You can now register or login with a different email.');
        })->name('2fa.cancel');
    });

/*
 * Storefront content: blog posts and promotions.
 *
 * Readable by anyone who can reach the panel, writable only by the owner. The client
 * was explicit that changes to the public site "should come from me only".
 */
Route::middleware(['auth', 'admin', 'check2fa', 'readonly', 'trading', 'preview'])
    ->prefix($secretPrefix)
    ->name('admin.')
    ->group(function () {
        Route::controller(\App\Http\Controllers\Admin\ContentController::class)
            ->prefix('content')
            ->name('content.')
            ->group(function () {
                Route::get('posts', 'posts')->name('posts.index');
                Route::get('promotions', 'promotions')->name('promotions.index');

                Route::middleware('owner')->group(function () {
                    Route::post('posts', 'storePost')->name('posts.store');
                    Route::put('posts/{post}', 'updatePost')->name('posts.update');
                    Route::delete('posts/{post}', 'destroyPost')->name('posts.destroy');

                    Route::post('promotions', 'storePromotion')->name('promotions.store');
                    Route::put('promotions/{promotion}', 'updatePromotion')->name('promotions.update');
                    Route::delete('promotions/{promotion}', 'destroyPromotion')->name('promotions.destroy');
                });
            });
    });

Route::middleware(['auth', 'admin', 'check2fa', 'readonly', 'datatable', 'trading'])
    ->prefix($secretPrefix)
    ->name('admin.')
    ->group(function () {

        Route::get('/change-password', [ChangePasswordController::class, 'index'])->name('change.password');
        Route::post('/change-password', [ChangePasswordController::class, 'update'])->name('change.password.update');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('relograde-balance', [DashboardController::class, 'getLiveBalance'])->name('relograde.balance');
        Route::get('/dashboard/chart-filter', [DashboardController::class, 'filterChartData'])->name('dashboard.chart.filter');
    
        Route::get('/product-mappings', [ProductsController::class, 'index'])->name('product-mappings.index');

        // Brands
        Route::group(['prefix' => 'brands'], function () {
            Route::controller(BrandsController::class)->group(function () {
                Route::get('/', 'index')->name('brands.index');
                Route::get('/data', 'data')->name('brands.data');
                Route::post('import', 'import')->name('brands.import');
                Route::post('stop', 'stop')->name('brands.stop');
            });
        });

        // Products
        Route::group(['prefix' => 'products'], function () {
            Route::controller(ProductsController::class)->group(function () {
                Route::match(['get', 'post'], '', 'index')->name('products.index');
                Route::match(['get', 'post'], 'products-data', 'data')->name('products.data');
                Route::get('edit/{product}', 'edit')->name('products.edit');
                Route::post('update/{product}', 'update')->name('products.update');
                Route::get('view/{product}', 'view')->name('products.view');
                Route::delete('delete/{product}', 'destroy')->name('products.delete');
                Route::post('import', 'importProducts')->name('products.import');
                Route::get('import-status', 'importStatus')->name('products.import.status');
                Route::post('stop-import', 'stopImport')->name('products.import.stop');
                // Assets sourced by hand, and raising a product for sourcing.
                Route::post('{product}/media', 'updateMedia')->name('products.media.update');
                Route::post('{product}/media/flag', 'flagMedia')->name('products.media.flag');

                Route::post('sync-to-g2g/{product}', 'syncSingleProduct')->name('products.sync.g2g');
                Route::post('bulk-sync-to-g2g', 'syncBulkProducts')->name('products.bulk_sync.g2g');
                Route::get('{product}/live-pricing', 'getLivePricing')->name('products.live.pricing');
            });
        });

        // Sync Logs
        Route::group(['prefix' => 'sync-logs'], function () {
            Route::controller(SyncLogController::class)->group(function () {
                Route::get('', 'index')->name('sync.logs.index');
                Route::get('sync-logs/all-data', 'allData')->name('sync.logs.all.data');
                Route::get('sync-logs/view/{syncLog}', 'view')->name('sync.logs.all.view');
            });
        });

        // Orders
        Route::group(['prefix' => 'orders'], function () {
            Route::controller(OrdersController::class)->group(function () {
                Route::match(['get', 'post'], '', 'index')->name('orders.index');
                Route::match(['get', 'post'], 'orders-data', 'data')->name('orders.data');
                Route::get('view/{order}', 'view')->name('orders.view');
                Route::delete('delete/{order}', 'destroy')->name('orders.delete');
                Route::post('import', 'importorders')->name('orders.import');
                Route::get('import-status', 'importStatus')->name('orders.import.status');
                Route::post('stop-import', 'stopImport')->name('orders.import.stop');
            });
        });

        // G2G Listings
        Route::group(['prefix' => 'g2g-listings'], function () {
            Route::controller(G2GListingController::class)->group(function () {
                Route::match(['get', 'post'], '', 'index')->name('g2g.listings.index');
                Route::match(['get', 'post'], 'g2g-listings-data', 'data')->name('g2g.listings.data');
                Route::get('edit/{product}', 'edit')->name('g2g.listings.edit');
                Route::post('update/{product}', 'update')->name('g2g.listings.update');
                Route::get('view/{product}', 'view')->name('g2g.listings.view');
                Route::delete('delete/{product}', 'destroy')->name('g2g.listings.delete');
                Route::post('import', 'importG2GListings')->name('g2g.listings.import');
                Route::get('import-status', 'importStatus')->name('g2g.listings.import.status');
                Route::post('stop-import', 'stopImport')->name('g2g.listings.import.stop');
            });
        });

        // Suppliers
        Route::group(['prefix' => 'suppliers'], function () {
            Route::controller(SupplierController::class)->group(function () {
                Route::match(['get', 'post'], '', 'index')->name('suppliers.index');
                Route::match(['get', 'post'], 'products-data', 'data')->name('suppliers.data');
                Route::get('create', 'create')->name('suppliers.create');
                Route::post('store', 'store')->name('suppliers.store');
                Route::get('edit/{supplier}', 'edit')->name('suppliers.edit');
                Route::put('update/{supplier}', 'update')->name('suppliers.update');
                Route::delete('delete/{supplier}', 'destroy')->name('suppliers.destroy');
                Route::post('{supplier}/toggle-status', 'toggleStatus')->name('suppliers.toggle-status');
            });
        });

        // G2G Services
        Route::group(['prefix' => 'g2g-services'], function () {
            Route::controller(G2GServicesController::class)->group(function () {
                Route::get('/', 'index')->name('g2g.services.index');
                Route::get('/data', 'data')->name('g2g.services.data');
                Route::post('import', 'import')->name('g2g.services.import');
            });
        });

        // G2G Offers
        Route::group(['prefix' => 'g2g-offers'], function () {
            Route::controller(G2GOfferController::class)->group(function () {
                Route::match(['get', 'post'], '', 'index')->name('g2g.offers.index');
                Route::match(['get', 'post'], 'g2g-offers-data', 'data')->name('g2g.offers.data');
                Route::get('view/{offer}', 'view')->name('g2g.offers.view');
                Route::post('import', 'importOffers')->name('g2g.offers.import');
                Route::post('stop-import', 'stopImportOffers')->name('g2g.offers.import.stop');
                Route::post('bulk-delete', 'bulkDestroy')->name('g2g.offers.bulk-delete');
                Route::get('{offer}/edit', 'edit')->name('g2g.offers.edit');
                Route::patch('{offer}', 'update')->name('g2g.offers.update');
                Route::delete('{offer}', 'destroy')->name('g2g.offers.delete');
                Route::post('{offer}/fetch-attributes', 'fetchAttributes')->name('g2g.offers.fetch-attributes');
            });
        });

        // G2G Orders
        Route::group(['prefix' => 'g2g-orders'], function () {
            Route::controller(G2GOrdersController::class)->group(function () {
                Route::get('', 'index')->name('g2g.orders.index');
                Route::get('data', 'data')->name('g2g.orders.data');
                Route::get('view/{id}', 'view')->name('g2g.orders.view');
                Route::post('import', 'importOrders')->name('g2g.orders.import');

                // Getting a stuck order moving. Retry is for held orders, which were
                // never bought; reconcile is for the ones a supplier went quiet on,
                // where a person decides whether money actually moved.
                Route::post('{id}/retry', 'retry')->name('g2g.orders.retry');
                Route::post('{id}/reconcile', 'reconcile')->name('g2g.orders.reconcile');

                // Delivering a held order with a code bought by hand.
                Route::post('{id}/manual/check', 'manualCheck')->name('g2g.orders.manual.check');
                Route::post('{id}/manual/push', 'manualPush')->name('g2g.orders.manual.push');
            });
        });

        // Markup Rules
        Route::group(['prefix' => 'markup-rules'], function () {
            Route::controller(MarkupRuleController::class)->group(function () {
                Route::get('/', 'index')->name('markup.rules.index');
                Route::post('update', 'update')->name('markup.rules.update');
                Route::post('auto-save', 'autoSave')->name('markup.rules.auto.save');
                Route::post('store', 'store')->name('markup.rules.store');
                Route::post('{rule}/rescope', 'rescope')->name('markup.rules.rescope');
                Route::delete('{rule}', 'destroy')->name('markup.rules.destroy');
            });
        });

        // Invoices — supplier purchases, wallet top-ups, consumer sales (NZD)
        Route::group(['prefix' => 'invoices'], function () {
            Route::controller(InvoicesController::class)->group(function () {
                Route::get('/', 'index')->name('invoices.index');
                Route::post('backfill', 'backfill')->name('invoices.backfill');
                Route::post('manual', 'storeManual')->name('invoices.manual');
                Route::get('{invoice}/download', 'download')->name('invoices.download');
                Route::post('{invoice}/retry-download', 'retryDownload')->name('invoices.retry.download');
                Route::delete('{invoice}', 'destroy')->name('invoices.destroy');
            });
        });

        // Marketplace listings — G2G and G2A controlled independently
        Route::group(['prefix' => 'marketplace-listings'], function () {
            Route::controller(MarketplaceListingsController::class)->group(function () {
                Route::get('/', 'index')->name('marketplace.listings.index');
                Route::get('filtered-ids', 'filteredIds')->name('marketplace.listings.filteredIds');
                Route::post('selection-status', 'selectionStatus')->name('marketplace.listings.selectionStatus');
                Route::post('toggle', 'toggle')->name('marketplace.listings.toggle');
                Route::post('bulk-toggle', 'bulkToggle')->name('marketplace.listings.bulk');

                // The one sync operation. Moved here from the products screen on
                // 25 Aug: pushing belongs with the decision about what is on sale.
                Route::post('sync', 'sync')->name('marketplace.listings.sync');
            });
        });

        // Supplier integrations — connection status and environment
        Route::group(['prefix' => 'supplier-integrations'], function () {
            Route::controller(SupplierStatusController::class)->group(function () {
                Route::get('/', 'index')->name('suppliers.status.index');
                Route::post('test', 'test')->name('suppliers.status.test');
                Route::post('inspect-invoices', 'inspectInvoices')->name('suppliers.status.inspect.invoices');
            });
        });

        // System Alerts — conditions that need an operator
        Route::group(['prefix' => 'alerts'], function () {
            Route::controller(AlertsController::class)->group(function () {
                Route::get('/', 'index')->name('alerts.index');
                Route::post('acknowledge', 'acknowledge')->name('alerts.acknowledge');
                Route::post('resolve', 'resolve')->name('alerts.resolve');
            });
        });

        // Product Match Reviews — products the matcher would not guess at
        Route::group(['prefix' => 'match-reviews'], function () {
            Route::controller(MatchReviewController::class)->group(function () {
                Route::get('/', 'index')->name('match.reviews.index');
                Route::get('candidates', 'candidates')->name('match.reviews.candidates');
                Route::get('g2a-candidates', 'g2aCandidates')->name('match.reviews.g2a-candidates');
                Route::post('override', 'store')->name('match.reviews.override.store');
                Route::post('override/remove', 'destroy')->name('match.reviews.override.destroy');
            });
        });

        // Settings
        Route::group(['prefix' => 'settings'], function () {
            Route::controller(SettingsController::class)->group(function () {
                Route::get('/', 'index')->name('settings.index');
                Route::post('update', 'update')->name('settings.update');
                Route::post('toggle-2fa', 'toggleTwoFactor')->name('settings.toggle2fa');
            });
        });

        // Vault subscriptions — read-only visibility, no activation/billing here.
        Route::group(['prefix' => 'subscriptions'], function () {
            Route::controller(SubscriptionsController::class)->group(function () {
                Route::get('/', 'index')->name('subscriptions.index');
                Route::get('{subscription}', 'show')->name('subscriptions.show');
            });
        });

        // A customer's store credit and DV Gold ledgers, with manual grant/adjust.
        Route::group(['prefix' => 'customers/{customer}'], function () {
            Route::controller(CustomerLedgersController::class)->group(function () {
                Route::get('credits', 'credits')->name('customers.credits');
                Route::post('credits', 'grantCredit')->name('customers.credits.grant');
                Route::get('loyalty', 'loyalty')->name('customers.loyalty');
                Route::post('loyalty', 'adjustLoyalty')->name('customers.loyalty.adjust');
            });
        });

        // Promotional bundles — exactly three products, create/edit/activate.
        Route::group(['prefix' => 'bundles'], function () {
            Route::controller(BundlesController::class)->group(function () {
                Route::get('/', 'index')->name('bundles.index');
                Route::get('create', 'create')->name('bundles.create');
                Route::post('/', 'store')->name('bundles.store');
                Route::get('{bundle}/edit', 'edit')->name('bundles.edit');
                Route::put('{bundle}', 'update')->name('bundles.update');
                Route::post('{bundle}/toggle', 'toggle')->name('bundles.toggle');
                Route::delete('{bundle}', 'destroy')->name('bundles.destroy');
            });
        });

    });