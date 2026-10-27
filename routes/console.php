<?php

use App\Jobs\ProcessRelogradeOrdersSync;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled work — plan Phase 2a Step 6
|--------------------------------------------------------------------------
|
| Intervals are staggered rather than all landing on the hour. Firing every
| supplier sync simultaneously is the fastest way to hit several rate limits at
| once, and the plan asks specifically for staggered per-supplier schedules.
|
| These only run if the scheduler is running on the server:
|
|     * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
|
| Nothing below is currently scheduled on the VPS. That crontab entry has to be
| added when this is deployed, or the catalog quietly stops updating.
|
*/

// Wallet balances. Checked often, because a wallet reaching zero stops fulfilment
// for every order routed to that supplier.
Schedule::command('suppliers:check-balances')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Catalog syncs, offset from each other and from the balance check.
//
// Written as raw cron on purpose. Chaining ->everyThreeHours()->at('00:20') does
// not stagger a three-hourly job — at() overwrites the hour field and silently
// turns it into a once-daily run at 00:20. The minute offset has to go in the cron
// expression itself.
Schedule::command('suppliers:sync --supplier=relograde')
    ->cron('20 */3 * * *')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('suppliers:sync --supplier=zendit')
    ->cron('35 */3 * * *')
    ->withoutOverlapping()
    ->runInBackground();

// Pulls Relograde's own order history into the "Supplier Purchases" screen.
// Previously only ever ran when someone clicked "Import" by hand, so a real
// purchase did not appear there until someone remembered to -- the client
// found the screen looking empty despite purchases having gone through.
// Every 30 minutes, not daily like the catalogue syncs above: this is what
// the dashboard is supposed to show as current, not a once-a-day snapshot.
Schedule::job(new ProcessRelogradeOrdersSync())
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// Supplier invoices, once a day and well clear of the catalog syncs.
//
// The window looks seven days back rather than one. Suppliers backdate invoices and
// settle them late, so a window that starts where the last one ended misses whatever
// arrived after we looked. Re-reading costs nothing — invoices are keyed by source
// and external id, so a second sighting updates the row instead of double-counting.
Schedule::command('suppliers:pull-invoices --days=7')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();

// Retries any invoice document still PENDING or FAILED, independent of the
// pull above's own 7-day lookback window -- a document that only becomes
// available later than that would otherwise sit unfetched until someone
// clicked "Retry" on the dashboard by hand. Offset from the pull itself so
// it reads figures already settled rather than racing the same invoices.
Schedule::command('invoices:retry-downloads')
    ->dailyAt('04:40')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('suppliers:sync --supplier=reloadly')
    ->cron('50 */3 * * *')
    ->withoutOverlapping()
    ->runInBackground();

// Keybin runs less often on purpose. Its catalogue is the largest by far and
// Cloudflare sits in front of the API rate-limiting bursts, so this connector is
// deliberately the gentlest of the set.
Schedule::command('suppliers:sync --supplier=keybin')
    ->cron('5 */6 * * *')
    ->withoutOverlapping()
    ->runInBackground();

// Classify anything that arrived without a storefront category.
//
// New products are classified as they are imported, so this only ever picks up
// stragglers: rows created before a rule existed, or an import that failed partway.
// Without it an unclassified product is simply invisible to the shop, which looks
// like missing stock rather than missing data.
Schedule::command('catalog:classify')
    ->dailyAt('03:10')
    ->withoutOverlapping()
    ->runInBackground();

// Carry supplier price and stock changes out to the live listings.
//
// Offset from the catalogue syncs rather than chasing them, so it reads costs that
// have settled rather than ones mid-import. Only listings that actually moved are
// pushed, so the cost of this is proportional to what we sell, not what we hold.
Schedule::command('listings:refresh')
    ->cron('45 */4 * * *')
    ->withoutOverlapping()
    ->runInBackground();

// Release pre-orders the day they launch. Runs early so a title is on general sale
// before anyone is awake to look for it.
Schedule::command('preorders:release')
    ->dailyAt('00:15')
    ->withoutOverlapping()
    ->runInBackground();

// DV Gold expiry, daily. Points that have run out of time must stop being counted:
// a balance that includes them sends a customer to checkout expecting a discount that
// is not there.
Schedule::command('loyalty:expire')
    ->dailyAt('02:20')
    ->withoutOverlapping()
    ->runInBackground();

// Subscription billing-period rollover and monthly store credit, daily. A period
// that has ended must roll forward before the next monthly credit is granted —
// doing both in one job keeps a credit from being issued against a stale period.
Schedule::command('subscriptions:issue-credits')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->runInBackground();

// Bookkeeping only -- a cancelled subscription whose period has actually run out
// becomes "expired" so reporting isn't full of long-over "cancelled" rows. Stops
// nothing on its own: cancel() already stops every perk the moment it runs, well
// before this ever sees the row. Offset a few minutes clear of the credit rollover
// above so the two never raced over the same table.
Schedule::command('subscriptions:expire-lapsed-cancellations')
    ->dailyAt('02:35')
    ->withoutOverlapping()
    ->runInBackground();

// Subscription store credit expiry, daily. Same reasoning as DV Gold above: a
// balance that still counts credit nobody can spend sends a customer to checkout
// expecting money that is not there.
Schedule::command('store-credit:expire')
    ->dailyAt('02:40')
    ->withoutOverlapping()
    ->runInBackground();

// Housekeeping. Sync entries accumulate continuously, so they are trimmed nightly
// at a quiet hour. Failures are kept for ninety days because they are what anyone
// actually goes back for; successes for fourteen.
Schedule::command('sync-logs:prune')
    ->dailyAt('03:40')
    ->withoutOverlapping()
    ->runInBackground();

// G2G catalogue sync, daily. Brands first so g2g_brands is fresh before the
// product walk reads it, an hour clear of every other schedule above.
Schedule::command('g2g:sync-brands')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground();

// Category discovery, not brand-based: reaches brands past G2G's 1,000-brand
// listing cap that a brand-based run can never dispatch a job for at all.
Schedule::command('g2g:sync-products --discover-by-category')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->runInBackground();

// Brand-based, scoped to brands our own catalogue actually sells (--only-mapped)
// rather than the full G2G brand list: the bare command would dispatch one job
// per G2G brand regardless of whether we carry it at all -- 6,450 jobs against
// this catalogue's own snapshot, most of them for brands nobody here sells.
// --only-mapped cuts that to what DigVault's own products need (roughly a
// thousand), which is what fills in a brand's products the first time for a
// service that has no real category at all to be reached by discovery above
// (Apple's case, confirmed) -- discovery and this command are complementary,
// neither replaces the other. An hour clear of the category-discovery run.
Schedule::command('g2g:sync-products --only-mapped')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/g2g-sync-products-mapped.log'));

// G2A catalogue sync, daily -- keeps g2a_products current so
// G2AProductMatcher (and therefore SyncProductToG2AJob's automatic matching)
// has something fresh to match against. No brand/category fan-out needed,
// unlike G2G -- see ProcessG2AProductsSync's own docblock. The existing
// listings:refresh schedule (above, every 4 hours) already carries any
// resulting drift out to G2A -- its own driftReason()/handle() branch on
// MarketplaceListing::MARKETPLACE_G2A are already generic, nothing new is
// needed there.
Schedule::command('g2a:sync-products')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->runInBackground();

/*
| CodesWholesale was removed from scope at the client's request (never
| connected -- see AppServiceProvider's own note on the removal).
|
| Brolexy was removed from scope at the client's request on 6 Aug.
*/
