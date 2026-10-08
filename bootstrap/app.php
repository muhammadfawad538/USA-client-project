<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::middleware('web')
                ->group(__DIR__.'/../routes/admin.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        
        // The prefix is resolved inside these callbacks rather than out here.
        //
        // This closure runs while the application is still being built, before the
        // config repository is bound, so config() is unavailable at this point. It
        // used to call env() instead — which works here but returns null once
        // `php artisan config:cache` has run, because a cached config means .env is
        // never loaded. On the VPS that would have sent every guest to a redirect
        // target that does not exist.
        //
        // Both callbacks are invoked per request, by which time config is ready.
        $middleware->redirectGuestsTo(function (Request $request) {
            $secretPrefix = config('admin.prefix');

            if ($request->is($secretPrefix.'/*') || $request->is($secretPrefix)) {
                return route('admin.login');
            }

            return '/login';
        });

        $middleware->redirectUsersTo(fn () => '/'.config('admin.prefix').'/dashboard');

        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'readonly' => \App\Http\Middleware\ReadOnlyForViewers::class,
            // Support staff reach the ticket queue and nothing else. Applied to the
            // trading side of the panel rather than screen by screen, so a screen
            // added later is closed to them until somebody decides otherwise.
            'trading'  => \App\Http\Middleware\SupportStaffAreLimited::class,
            // Publishing to the public site is the owner's alone, at the client's
            // request. A hidden button is not a permission, so it is enforced here.
            'owner'    => \App\Http\Middleware\OnlyOwnersPublish::class,
            // Finished work held back until it has been shown to the client.
            'preview'  => \App\Http\Middleware\HidesUnannouncedModules::class,
            'datatable' => \App\Http\Middleware\EnsureDataTablePaging::class,
            'check2fa' => \App\Http\Middleware\Check2FA::class,
            'storefront.locale' => \App\Http\Middleware\SetLocale::class,
            'customer.2fa.pending' => \App\Http\Middleware\EnsurePendingCustomerTwoFactor::class,
            'g2a.merchant' => \App\Http\Middleware\G2AMerchantAuth::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Force JSON for the API, and keep Laravel's default behaviour of answering
        // in JSON whenever the caller asked for it.
        //
        // Without the expectsJson() half, a failed validation on an admin AJAX
        // endpoint came back as a 302 HTML redirect instead of a 422 with the error
        // messages, so the dashboard silently did nothing on invalid input rather
        // than reporting what was wrong.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();