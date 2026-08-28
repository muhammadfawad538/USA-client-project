<?php

/*
 * TelescopeServiceProvider is deliberately absent.
 *
 * Telescope is a development dependency, so listing it here made
 * `composer install --no-dev` fatal: the class simply is not there, and the app
 * refuses to boot. Every deployment was therefore forced to install dev
 * dependencies, which is how Telescope ended up reachable in production, exposing
 * requests, exceptions and database queries with their bindings.
 *
 * It is registered conditionally in AppServiceProvider instead, only when the
 * package is actually installed and only outside production.
 */

return [
    App\Providers\AppServiceProvider::class,
];
