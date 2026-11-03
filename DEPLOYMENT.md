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

## Normal Deployment Sequence

The day-to-day flow: work happens on `dev/awais`, and only a merge into `main` goes to staging.

1. Push commits to `dev/awais`, open a PR, merge it into `main` on GitHub.
2. Locally, switch to `main` and pull the merge:
   ```
   git checkout main
   git pull origin main
   ```
3. Build frontend assets — there is no build step on the server, so this has to happen locally before deploying:
   ```
   npm install
   npm run build
   ```
4. Deploy the code — see "Deploying to staging" below for the exact rsync commands. If `rsync` isn't installed on your machine, see "No rsync on Windows? tar/scp fallback" further down instead.
5. If this deploy added any migrations, run them (check first with `--pretend` if unsure what will run):
   ```
   ssh root@187.127.119.246
   cd /home/dgstaging/app
   PHP=/opt/cpanel/ea-php83/root/usr/bin/php
   sudo -u dgstaging $PHP artisan migrate --force
   ```
6. Confirm it actually came back up, don't just assume it from a silent command:
   ```
   systemctl is-active dgstaging-queue.service   # expect: active
   curl -I https://staging.digvault.net/
   ```
7. If this deploy added or changed any credentials/settings (API keys, webhook secrets, etc.), re-check they're still saved correctly on staging's own admin Settings screen. Those live in the staging database, not in the deployed files — a local save never ships with the code, and a prior save can look "lost" simply because it was made against the wrong environment.

---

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

## No rsync on Windows? tar/scp fallback

A stock Windows machine (PowerShell or Git Bash, no WSL) has `ssh`, `scp` and
`tar`, but not `rsync` — confirmed 22 Oct 2026, nothing installs it by
default and none of winget/choco/MSYS2 had it available either. Installing
WSL (`wsl --install`, needs a restart) gets you real `rsync` and the exact
steps above; until then, this is the equivalent deploy using only what's
already there. **Run this from Git Bash, not PowerShell** — the heredoc and
`chmod`/`chown` syntax below are bash, and PowerShell will silently run each
line as a local Windows command instead of sending it to the server, which
looks like it's working but deploys nothing.

```
# 1. stop the worker
ssh root@187.127.119.246 'systemctl stop dgstaging-queue.service'

# 2. package the code locally, same exclusions as .rsyncignore
tar --exclude-from=.rsyncignore -czf /tmp/deploy.tar.gz .

# 3. upload it
scp /tmp/deploy.tar.gz root@187.127.119.246:/tmp/

# 4. extract, fix ownership/permissions, rebuild caches, restart the worker
ssh root@187.127.119.246 'bash -s' <<'EOS'
cd /home/dgstaging/app
tar -xzf /tmp/deploy.tar.gz
rm /tmp/deploy.tar.gz
chown -R dgstaging:dgstaging .
find . -type d -exec chmod 755 {} +
find . -type f -exec chmod 644 {} +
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

What this does **not** do, unlike real rsync with `--delete`: a file removed
from the repo stays behind on the server, orphaned rather than cleaned up.
Harmless (nothing routes to it) but not exact. If a deploy deleted files
that matter, remove them on the server by hand after extracting.

`.rsyncignore` itself doesn't exclude this repo's own stray `deploy*.tar.gz`
files or the local `.claude/` directory (an AI tool's own working files,
not part of the app) — both get swept into the tar harmlessly, but delete
them after extracting on the server if you want to keep it tidy:
```
rm -f deploy-dev-awais-gamekey.tar.gz deploy-latest.tar.gz deploy-sidebar-staging.tar.gz deploy.tar.gz
rm -rf .claude
```

## PowerShell version (no Git Bash)

If you're deploying straight from a plain PowerShell terminal (e.g. the VS Code
terminal on Windows) instead of Git Bash, the bash syntax above won't work as-is.
Run this instead — confirmed working end to end on 3 Nov 2026.

```powershell
# 1. stop the worker
ssh root@187.127.119.246 'systemctl stop dgstaging-queue.service'

# 2. package the code locally — use a Windows temp path, not /tmp
tar --exclude-from=.rsyncignore -czf "$env:TEMP\deploy.tar.gz" .

# 3. upload it
scp "$env:TEMP\deploy.tar.gz" root@187.127.119.246:/tmp/

# 4. extract, fix ownership/permissions, rebuild caches, restart the worker
ssh root@187.127.119.246 'cd /home/dgstaging/app; tar -xzf /tmp/deploy.tar.gz; rm /tmp/deploy.tar.gz; chown -R dgstaging:dgstaging .; find . -type d -exec chmod 755 {} +; find . -type f -exec chmod 644 {} +; mkdir -p storage/logs storage/framework/{cache,sessions,views} bootstrap/cache; chmod -R 775 storage bootstrap/cache; chmod 640 .env; chmod 755 artisan; chown -R dgstaging:dgstaging storage bootstrap/cache; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; sudo -u dgstaging $PHP artisan view:clear; sudo -u dgstaging $PHP artisan config:cache; sudo -u dgstaging $PHP artisan route:cache; sudo -u dgstaging $PHP artisan view:cache; systemctl start dgstaging-queue.service'

# 5. run any new migrations
ssh root@187.127.119.246 'cd /home/dgstaging/app; PHP=/opt/cpanel/ea-php83/root/usr/bin/php; sudo -u dgstaging $PHP artisan migrate --force'

# 6. confirm it's back up
ssh root@187.127.119.246 'systemctl is-active dgstaging-queue.service'
ssh root@187.127.119.246 "curl -sS -o /dev/null -w 'Staging HTTP: %{http_code}\n' https://staging.digvault.net"
```

Why it's written this way, and the exact mistakes that cost time the first time:

- **Use `/tmp` only on the remote side, never locally.** PowerShell's `tar.exe`
  has no `/tmp` on Windows — it fails with `tar.exe: Failed to open
  '/tmp/deploy.tar.gz'`. Build the archive to `$env:TEMP` locally; `/tmp` is
  fine once it's inside an `ssh '...'` string, because that part runs on the
  Linux server.
- **No heredocs (`<<'EOS' ... EOS`) in PowerShell** — it doesn't understand
  that syntax at all, and will try to run each following line as a local
  Windows command instead of sending it to the server. This silently "looks
  like it's working" while deploying nothing. Instead, put the whole remote
  script on one line as a single **single-quoted** string with `;` between
  commands — single quotes stop PowerShell from touching `$PHP` etc. inside
  it, so it reaches the server literally and bash expands it there.
- **`curl` in PowerShell is secretly `Invoke-WebRequest`**, which doesn't take
  `-I`/`-sS`/`-w` the same way. Either call `curl.exe` explicitly, or (safer)
  just run `curl` *through* `ssh` so it executes on the Linux box, where it's
  the real curl.
- **Don't test `https://staging.digvault.net` from your own machine** if DNS
  doesn't resolve it there — `curl: (6) Could not resolve host` from a local
  terminal is a local DNS problem, not a failed deploy. Check from the server
  itself instead (see step 6 above).
- **`Select-String` doesn't exist once you're `ssh`'d into the Linux server**
  — that's a PowerShell-only cmdlet. Once a command is piped on the remote
  side, use `grep` instead, e.g.:
  ```powershell
  ssh root@187.127.119.246 "cd /home/dgstaging/app && php artisan migrate:status | grep -E 'your_migration_name'"
  ```
- **`tar: Ignoring unknown extended header keyword 'SCHILY.fflags'`** on
  extraction is harmless noise from Windows `tar.exe`'s archive format — not
  an error, ignore it.
- You'll be asked for the server's root password on every single `ssh`/`scp`
  call above — that's expected on a machine that hasn't had its SSH key
  added yet, not a sign something's broken.

---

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
