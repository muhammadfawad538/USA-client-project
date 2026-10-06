<?php

use App\Http\Controllers\Storefront\AccountController;
use App\Http\Controllers\Storefront\BasketController;
use App\Http\Controllers\Storefront\BlogController;
use App\Http\Controllers\Storefront\BundleController;
use App\Http\Controllers\Storefront\CatalogueController;
use App\Http\Controllers\Storefront\PasswordResetController;
use App\Http\Controllers\Storefront\ProductRequestController;
use App\Http\Controllers\Storefront\GiftCardController;
use App\Http\Controllers\Storefront\PreorderController;
use App\Http\Controllers\Storefront\SubscriptionController;
use App\Http\Controllers\Storefront\SupportController;
use App\Http\Controllers\Storefront\TwoFactorController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Storefront — Phase 3
|--------------------------------------------------------------------------
|
| DigVault's own shop, as opposed to the marketplaces we also sell on. The
| commercial reason it exists: marketplace commission comes off every sale there,
| the marketplace owns the customer, and the loyalty scheme, subscriptions and gift
| cards in the brand portfolio are only possible on a site we control.
|
| The catalogue rules here are the client's and apply to this shop alone. Global
| products always show; region-locked ones appear only for visitors in that region.
| G2G, G2A and Eneba carry the whole catalogue and are unaffected by any of it.
|
*/

Route::name('shop.')->middleware('storefront.locale')->group(function () {
    Route::get('/', [CatalogueController::class, 'home'])->name('home');
    Route::get('/search', [CatalogueController::class, 'search'])->name('search');

    // What has just landed, and the picker for finding one thing among thousands.
    Route::get('/new-releases', [CatalogueController::class, 'newReleases'])->name('new-releases');
    Route::get('/picker', [CatalogueController::class, 'picker'])->name('picker');

    /*
     * Ask us for something we do not carry.
     *
     * Open to anyone, no account needed: somebody who cannot find what they came
     * for is exactly the person least likely to register first. Throttled in the
     * controller instead.
     */
    // Cheapest first, for shoppers who lead with price.
    Route::get('/budget', [CatalogueController::class, 'budget'])->name('budget');

    Route::get('/request-a-product', [ProductRequestController::class, 'create'])->name('request-product');
    Route::post('/request-a-product', [ProductRequestController::class, 'store'])->name('request-product.store');

    Route::post('/region', [CatalogueController::class, 'chooseRegion'])->name('region');
    Route::post('/currency', [CatalogueController::class, 'chooseCurrency'])->name('currency');
    Route::post('/language', [CatalogueController::class, 'chooseLocale'])->name('locale');

    /*
     * Built, tested, and held back until the client has been walked through it.
     *
     * Basket, accounts, DV Gold, support, gift cards, pre-orders and the blog. The
     * 'preview' middleware answers 404 while they are unannounced, so a guessed URL
     * does not reveal what a hidden menu link was meant to conceal.
     */
    Route::middleware('preview')->group(function () {
        /*
         * The basket.
         *
         * Available to guests: a shopper fills one and decides about registering
         * afterwards, and signing in adopts what they already had. Requiring an account
         * first is how a sale becomes an abandoned cart.
         */
        Route::get('/basket', [BasketController::class, 'show'])->name('basket');
        Route::post('/basket/add/{slug}', [BasketController::class, 'add'])->name('basket.add');
        Route::post('/basket/add-bundle/{bundle}', [BasketController::class, 'addBundle'])->name('basket.add-bundle');
        Route::post('/basket/{item}', [BasketController::class, 'update'])->name('basket.update');
        Route::delete('/basket/{item}', [BasketController::class, 'remove'])->name('basket.remove');

        /*
         * DV gift cards.
         *
         * Checking a balance is open to anyone holding a code, because a gift card is
         * usually held by somebody who has never visited the site. Attaching one to an
         * account is what needs a sign-in.
         */
        Route::get('/gift-cards', [GiftCardController::class, 'index'])->name('gift-cards');
        Route::post('/gift-cards/check', [GiftCardController::class, 'check'])->name('gift-cards.check');
        Route::post('/gift-cards/claim', [GiftCardController::class, 'claim'])
            ->middleware('auth:customer')->name('gift-cards.claim');

        // Buying a card for someone else. Signed in only — same reasoning as
        // subscribing: this is billing a specific person's account.
        Route::middleware('auth:customer')->group(function () {
            Route::get('/gift-cards/purchase', [GiftCardController::class, 'purchaseForm'])->name('gift-cards.purchase');
            Route::post('/gift-cards/purchase', [GiftCardController::class, 'purchase']);
        });

        /*
         * Vault subscriptions (Silver/Gold/Diamond).
         *
         * Browsing the tiers is open, same reasoning as pre-orders: subscribing
         * needs an account, because it is billing a specific person.
         */
        Route::get('/subscriptions', [SubscriptionController::class, 'pricing'])->name('subscriptions');
        Route::post('/subscriptions/{tier}', [SubscriptionController::class, 'subscribe'])
            ->whereIn('tier', ['silver', 'gold', 'diamond'])
            ->middleware('auth:customer')->name('subscriptions.subscribe');

        // Promotional bundles. Browsing only, open to anyone — nothing here is
        // bought yet.
        Route::get('/bundles', [BundleController::class, 'index'])->name('bundles');

        // The blog. Only live posts are reachable, including by direct URL: serving a
        // scheduled post because somebody knew the slug would make the date meaningless.
        Route::get('/blog', [BlogController::class, 'index'])->name('blog');
        Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

        /*
         * Pre-orders. Browsing what is coming is open; reserving needs an account,
         * because a reservation is a promise to a person at a price.
         */
        Route::get('/preorders', [PreorderController::class, 'index'])->name('preorders');
        Route::middleware('auth:customer')->group(function () {
            Route::post('/preorders/{slug}', [PreorderController::class, 'reserve'])->name('preorders.reserve');
            Route::delete('/preorders/{reference}', [PreorderController::class, 'cancel'])->name('preorders.cancel');
        });

        // Shopper accounts, on their own guard. Nothing here touches the staff table.
        Route::middleware('guest:customer')->group(function () {
            Route::get('/register', [AccountController::class, 'showRegister'])->name('register');
            Route::post('/register', [AccountController::class, 'register']);
            Route::get('/login', [AccountController::class, 'showLogin'])->name('login');
            Route::post('/login', [AccountController::class, 'login']);

            /*
             * Email 2FA. A valid register()/login() submission lands here rather
             * than an authenticated session directly — see
             * AccountController::startTwoFactorChallenge(). Gated by
             * customer.2fa.pending so these only render mid-flow, not cold.
             */
            Route::middleware('customer.2fa.pending')->group(function () {
                Route::get('/verify-2fa', [TwoFactorController::class, 'show'])->name('2fa.verify');
                Route::post('/verify-2fa', [TwoFactorController::class, 'verify']);
                Route::post('/verify-2fa/resend', [TwoFactorController::class, 'resend'])->name('2fa.resend');
                Route::get('/verify-recovery-code', [TwoFactorController::class, 'showRecovery'])->name('2fa.recovery');
                Route::post('/verify-recovery-code', [TwoFactorController::class, 'verifyRecovery']);
            });

            // Forgot/reset password — OTP-verified, same as above: the new-password
            // form is only reachable once PasswordResetController::verify() has
            // confirmed the emailed code.
            Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.forgot');
            Route::post('/forgot-password', [PasswordResetController::class, 'sendOtp']);
            Route::get('/reset-password/verify', [PasswordResetController::class, 'showVerify'])->name('password.verify');
            Route::post('/reset-password/verify', [PasswordResetController::class, 'verify']);
            Route::post('/reset-password/resend', [PasswordResetController::class, 'resend'])->name('password.resend');
            Route::get('/reset-password', [PasswordResetController::class, 'showReset'])->name('password.reset');
            Route::post('/reset-password', [PasswordResetController::class, 'reset']);
        });

        Route::middleware('auth:customer')->group(function () {
            Route::get('/account', [AccountController::class, 'dashboard'])->name('account');
            Route::get('/account/dv-gold', [AccountController::class, 'loyalty'])->name('loyalty');
            Route::post('/account/dv-gold/redeem', [AccountController::class, 'redeemLoyalty'])->name('loyalty.redeem');
            Route::get('/account/subscription', [SubscriptionController::class, 'dashboard'])->name('account.subscription');
            Route::post('/account/subscription/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->name('account.subscription.cancel');
            Route::post('/account/subscription/{subscription}/claim-gift-card', [SubscriptionController::class, 'claimGiftCard'])->name('account.subscription.claim-gift-card');
            Route::get('/account/recovery-codes', [TwoFactorController::class, 'showRecoveryCodesOnce'])->name('account.recovery-codes');
            Route::post('/account/recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('account.recovery-codes.regenerate');
            Route::post('/logout', [AccountController::class, 'logout'])->name('logout');

            // Support. Signed in only, because a ticket is tied to a person and their
            // orders, and an anonymous one has nobody to answer.
            Route::get('/support', [SupportController::class, 'index'])->name('support');
            Route::get('/support/new', [SupportController::class, 'create'])->name('support.create');
            Route::post('/support', [SupportController::class, 'store'])->name('support.store');
            Route::get('/support/{reference}', [SupportController::class, 'show'])->name('support.show');
            Route::post('/support/{reference}/reply', [SupportController::class, 'reply'])->name('support.reply');
        });
    });

    // Below the fixed paths, so a category can never shadow one of them.
    Route::get('/c/{category}', [CatalogueController::class, 'category'])->name('category');
    Route::get('/p/{slug}', [CatalogueController::class, 'product'])->name('product');
});
