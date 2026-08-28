# Servers, domains and deployment

Everything about where this runs. Read the section on production before touching
anything on the server.

## The one thing to know first

There are two completely separate installations of DigVault on the same server.

- **Production** is the old Phase 1 build. It is live, it still trades, and we have
  been told not to touch it
- **Staging** is our work. This is the one to deploy to

They have separate directories, separate databases, separate queue workers and
separate domains. Confusing the two is the most expensive mistake available here.

## The server

- **VPS IP** `187.127.119.246`
- cPanel server running CloudLinux, PHP 8.3 at
  `/opt/cpanel/ea-php83/root/usr/bin/php`
- Root SSH access, key based
- Both installations live on this one box

## Domains and what lives at each

| URL | What it is | Directory |
|---|---|---|
| `https://digvault.net` | Production. The old Phase 1 app. Do not touch | `/home/digvault/public_html` |
| `https://staging.digvault.net` | Staging. Our storefront and dashboard | `/home/dgstaging/app` |

Full addresses for each part:

**Staging, which is where our work lives**

- Storefront home `https://staging.digvault.net`
- Category pages `https://staging.digvault.net/c/game_keys` and the other
  categories, `gift_cards`, `gaming_gift_cards`, `payment_cards`, `software`
- A product page `https://staging.digvault.net/p/<product-slug>`
- Search `https://staging.digvault.net/search?q=xbox`
- New releases `https://staging.digvault.net/new-releases`
- Vault picker `https://staging.digvault.net/picker`
- Dashboard login `https://staging.digvault.net/review-gateway/central-vault-login`
- Dashboard `https://staging.digvault.net/review-gateway/dashboard`

**Production, for reference only**

- Cover page `https://digvault.net`, which is a single Blade view at
  `resources/views/welcome.blade.php` in the production directory
- It has its own dashboard on its own admin path. We do not use it

## The admin path is not /admin

The dashboard address is set per environment by `ADMIN_PREFIX` in `.env`. It is
deliberately unguessable, because an admin login page that is easy to find is an
invitation.

- Staging uses `review-gateway`
- A local machine should pick its own value
- Never leave it at a default and never commit a real one

## Databases

Separate per environment. Nothing is shared.

- Staging database `digvault_staging`, user `digvault_stg`
- Production has its own database, which we do not connect to
- Credentials are in each environment's `.env`, which is never committed

## Queue workers, and the trap

Both installations run a queue worker, and they look almost identical in a process
list. This has already caused one accident.

- **Staging** runs under systemd as `dgstaging-queue.service`, unit file at
  `/etc/systemd/system/dgstaging-queue.service`
- **Production** runs under PM2 as `g2g-queue`, as root, with its working directory
  at `/home/digvault/public_html`. There is also `g2g-reverb`

A bare `artisan queue:work` with no arguments in the process list is **production's**.
Before killing any worker process:

```
readlink /proc/<pid>/cwd
```

If that prints `/home/digvault/public_html`, leave it alone.

Also note `pkill -f "dgstaging/app/artisan queue:work"` will kill the SSH session
running it, because the remote shell's own command line contains the pattern.
Collect the pids with `pgrep` and kill them individually.

## Deploying to staging

Deploys are an rsync of the local working copy. There is no CI.

Stop the worker first. A running job holds the old code in memory, and the
permissions pass races its writes. Three syncs failed this way before we started
stopping it.

```
# 1. stop the worker
ssh root@187.127.119.246 'systemctl stop dgstaging-queue.service'

# 2. push the code
rsync -az --delete --exclude-from=.rsyncignore \
  ./ root@187.127.119.246:/home/dgstaging/app/

# 3. fix ownership and permissions, rebuild caches, start the worker
ssh root@187.127.119.246 'bash -s' <<'EOS'
cd /home/dgstaging/app
chown -R dgstaging:dgstaging .
find . -type d -exec chmod 755 {} + ; find . -type f -exec chmod 644 {} +
mkdir -p storage/logs storage/framework/{cache,sessions,views} bootstrap/cache
chmod -R 775 storage bootstrap/cache
chmod 640 .env
chmod 755 artisan
chown -R dgstaging:dgstaging storage bootstrap/cache
PHP=/opt/cpanel/ea-php83/root/usr/bin/php
sudo -u dgstaging $PHP artisan view:clear
sudo -u dgstaging $PHP artisan config:cache
sudo -u dgstaging $PHP artisan route:cache
sudo -u dgstaging $PHP artisan view:cache
systemctl start dgstaging-queue.service
EOS
```

Notes on that:

- `.rsyncignore` is what keeps the server's own `.env` from being overwritten by
  yours. Check it before changing the rsync command
- `--delete` means anything not in your working copy is removed on the server. This
  is why `.rsyncignore` matters
- Front end assets are built locally with `npm run build` and rsynced. There is no
  build step on the server
- Because of that, anything Vite inlines at build time picks up **your** local
  values. This already shipped a developer's `127.0.0.1` websocket address to
  every environment. Broadcast settings are now read from meta tags at page load
  instead, and anything environment specific should be too

## The cPanel shim at the repo root

`index.php` and `.htaccess` at the top level are not stray files. cPanel serves the
account root rather than Laravel's `public` directory, so those two forward requests
into `public/index.php`. Keep them.

## Features hidden on staging

Part of the storefront is built and tested but not yet shown to the client.

- `STOREFRONT_PREVIEW_MODULES=false` on staging hides customer accounts, basket,
  loyalty, DV gift cards, pre-orders, blog, promotions and support
- Those routes return 404 rather than merely losing their menu links, because a
  hidden link is not concealment
- It defaults to true, so everything is visible locally and in tests

## Live money switches

All false, on every environment, until launch. Repeated here because it matters.

- `SUPPLIER_LIVE_ORDERS_ENABLED`
- `G2G_LIVE_STORE_WRITES_ENABLED`
- `G2A_LIVE_STORE_WRITES_ENABLED`
- `STRIPE_LIVE_ENABLED`

## Watching a catalogue import

Imports run as queued jobs in slices, and a full Keybin import takes about
45 minutes.

```
php artisan suppliers:resync-all --status   one look
php artisan suppliers:resync-all --watch    redraws every five seconds
```

The heartbeat column is the useful one. It shows seconds since the import last
moved, so a stalled run looks different from a slow one.
