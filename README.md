# DigVault

Automated digital goods resale. The system buys digital products from wholesale
suppliers and resells them on marketplaces and on its own storefront, with no human
in the loop between the customer paying and the code being delivered.

- A customer buys a game key or gift card on G2G, G2A, or our own shop
- The system picks the cheapest supplier that actually has stock
- It buys the code, delivers it to the customer, and keeps the difference
- All of it happens in seconds, automatically

The point of the product is that at fifty thousand products across several
marketplaces, doing this by hand is impossible.

## Contents

- [Tech stack](#tech-stack)
- [Running it locally](#running-it-locally)
- [How the code is laid out](#how-the-code-is-laid-out)
- [Suppliers and marketplaces](#suppliers-and-marketplaces)
- [Safety rules that must not be undone](#safety-rules-that-must-not-be-undone)
- [Useful commands](#useful-commands)
- [Tests](#tests)
- [Servers, domains and deployment](DEPLOYMENT.md)

## Tech stack

- PHP 8.3
- Laravel 13.8
- MariaDB 10.11 on the servers, MySQL locally
- Blade templates, Alpine.js 3, Tailwind CSS 3
- Vite 8 for asset building
- Queues on the database driver
- Laravel Reverb for websockets, used for live dashboard updates
- PHPUnit 12

## Running it locally

You need PHP 8.3, Composer, Node 20 or newer, and MySQL or MariaDB.

1. Install dependencies

   ```
   composer install
   npm install
   ```

2. Create your environment file

   ```
   cp .env.example .env
   php artisan key:generate
   ```

3. Create a database and point `.env` at it

   ```
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_DATABASE=digvault_local
   DB_USERNAME=your_user
   DB_PASSWORD=your_password
   ```

4. Set your own admin path. The dashboard is deliberately not at `/admin`

   ```
   ADMIN_PREFIX=pick-something-unguessable
   ```

5. Run the migrations

   ```
   php artisan migrate
   ```

6. Build the front end and start the server

   ```
   npm run build
   php artisan serve
   ```

7. Run the queue worker in a second terminal. Catalogue imports and order
   fulfilment are queued jobs, so without this nothing happens in the background

   ```
   php artisan queue:work
   ```

The shop is then at `http://127.0.0.1:8000` and the dashboard at
`http://127.0.0.1:8000/<your ADMIN_PREFIX>`.

You will have no products until you add supplier credentials and run an import.
Supplier keys go in `.env`, or through the dashboard under Settings once you can
log in. Every supplier has a sandbox mode, and no live order can be placed while
the safety switches below are off.

## How the code is laid out

Ordinary Laravel, with the business logic kept in services rather than controllers.

- `app/Services/Suppliers/` the five supplier connectors and the routing engine
  that decides which one to buy from
- `app/Services/Marketplaces/` marketplace connectors, currently G2A. G2G predates
  this structure and lives in `app/Services/G2GService.php`
- `app/Services/Catalog/` categories, regions, and media requirements. This is
  where a product is decided to be a game key or a gift card
- `app/Services/Fulfilment/` what happens when an order arrives: preflight checks,
  buying, delivering, and recovering when something goes wrong
- `app/Services/Storefront/` the shop: what a visitor may see, prices, basket,
  loyalty, gift cards, pre-orders
- `app/Services/Pricing/` markup rules
- `app/Jobs/` queued work, mostly catalogue imports and marketplace pushes
- `app/Console/Commands/` operational commands, listed further down
- `resources/views/storefront/` the shop
- `resources/views/admin/` the dashboard

## Suppliers and marketplaces

We buy from these:

- **Keybin** connected, the biggest. A marketplace of many merchants, so the
  connector picks one listing per product using the client's quality rules
- **Zendit** connected. Three separate catalogues behind one connector
- **Reloadly** connected, sandbox credentials only so far
- **Relograde** connected
- **CodesWholesale** code is written but it has never run, no credentials yet

We sell on these:

- **G2G** working
- **G2A** connector written and verified against their sandbox, waiting on the
  client for dashboard access
- **Eneba** not started

## Safety rules that must not be undone

Four switches control whether the system can spend real money. All of them default
to false and all of them must stay false until launch.

- `SUPPLIER_LIVE_ORDERS_ENABLED` buying from suppliers
- `G2G_LIVE_STORE_WRITES_ENABLED` writing to the G2G store
- `G2A_LIVE_STORE_WRITES_ENABLED` writing to the G2A store
- `STRIPE_LIVE_ENABLED` taking real payments

No real order has ever been placed by this system. Please keep it that way while
testing.

Two rules are enforced throughout the code on purpose:

- **Never invent a currency or a region.** If a supplier does not say, the product
  is held back rather than guessed at. A wrong region means a customer buys a key
  they cannot redeem
- **Silence is not refusal.** An order that gets no answer is recorded as unknown,
  never as failed. Retrying an order that did in fact go through buys the product
  twice, which is how the previous system lost money

## Useful commands

```
php artisan suppliers:resync-all --rate=20   re-import every supplier, one at a time
php artisan suppliers:resync-all --watch     live progress with a heartbeat
php artisan suppliers:sync --supplier=keybin import a single supplier
php artisan catalog:classify --fresh         recategorise the whole catalogue
php artisan catalog:audit-media              report which products lack images or copy
php artisan catalog:prune-orphans --dry-run  rows with no supplier behind them
php artisan catalog:correct-regions          fix products wrongly marked worldwide
php artisan suppliers:check-balances         supplier wallet balances
```

The scheduled jobs are all defined in `routes/console.php`, including how often each
supplier is imported.

## Tests

```
php artisan test
```

There are 842 tests and they all pass. Every outbound call is faked, so the suite
never touches a supplier API and can never place an order.

The tests are worth reading before changing anything in the catalogue or fulfilment
code. Most of them exist because something went wrong once, and the comment above
each one says what.
