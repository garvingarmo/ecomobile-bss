# Server notes (GoDaddy VPS, until the move to Google Cloud)

No secrets in this file. Every server command is run by the owner.

## The machine

- AlmaLinux 9.9, cPanel / WHM 138. Data centre: Phoenix, Arizona.
- PHP: ea-php85 (8.5.13) for every site (portal, likeprod, oldportal; the BSS too). ea-php84 (8.4.28) is installed
  and unused. Leftover ea-php81/82/83 folders were removed on Dec 3 2026 (backup `/root/ea-php81-83-leftovers-20261203.tgz`).
- PWG accepts API calls from this server's IP (registered); the server's firewall allows outgoing port 22712.

## Redis (installed Dec 3 2026)

- Package `redis` 6.2 from AlmaLinux AppStream, service `redis` (enabled at boot).
- Listens on `127.0.0.1:6379` and `[::1]:6379` only. Password required; `maxmemory 256mb`, `maxmemory-policy noeviction`
  (queued jobs are never dropped).
- Settings: `/etc/redis/redis.conf` = the package's original (`/etc/redis/redis.conf.orig`) plus one block headed
  `# EcoMobile BSS (Dec 2026)`.
- The password lives only in `/root/bss-redis.secret` (root, mode 600) and in Redis's settings. The BSS install copies it
  into the BSS `.env` on the server; it is never printed or pasted.
- Check: `REDISCLI_AUTH="$(cat /root/bss-redis.secret)" redis-cli ping` → `PONG`.
- The BSS uses the Predis library (no PHP extension added to cPanel's PHP).

## The BSS site (installed Dec 3 2026)

- cPanel account `bssadmin`, domain `bss.ecomobile.com` (ea-php85, AutoSSL). Code in `/home/bssadmin/bss` (git, read-only
  deploy key `/home/bssadmin/.ssh/bss_deploy`); `public_html` is a link to `/home/bssadmin/bss/public` (cPanel's original
  folder kept as `public_html.cpanel-original`).
- Composer: `/home/bssadmin/bin/composer`, run as `php -d allow_url_fopen=1 …` (allow_url_fopen stays off for the sites).
- Database `bssadmin_bss`, user `bssadmin_bss` (cPanel). `.env` is mode 600; its secrets were written with
  `tools/env-set.php` (never printed). Cron: `schedule:run` every minute as bssadmin.
- `GOOGLE_MAPS_API_KEY` (address search on the customer form): the portal's key. The portal keeps it **encrypted** in its
  `.env` (decrypted with the portal's APP_KEY in its AppServiceProvider); the BSS keeps it plain. Copied Dec 4 2026 by
  decrypting it inside the portal and piping it into `tools/env-set.php` (never printed). The key allows
  `bss.ecomobile.com/*` in Google Cloud (Credentials → the key → Websites). A new key: same two steps.
- Commands run as root and always start with `cd /home/bssadmin/bss &&` (never rely on the current folder):
  `cd /home/bssadmin/bss && runuser -u bssadmin -- env HOME=/home/bssadmin /opt/cpanel/ea-php85/root/usr/bin/php artisan …`
- Update: automatic (docs/DEPLOY.md). By hand, only for an update with a migration: `cd /home/bssadmin/bss && runuser -u bssadmin -- env HOME=/home/bssadmin git pull --ff-only` (then `migrate --pretend`, then `migrate --force`).
- Checks: `artisan bss:health` (read-only), `artisan supplier:lookup pwg sim|line …` (read-only).
- **Updates itself: Dec 4 2026.** After the tests pass on main, GitHub runs `bss-pull.sh` here (docs/DEPLOY.md). Updates
  with a migration or composer change are refused by it and stay with the owner.
- **First EcoMobile plan live: Dec 4 2026.** `ECO-1GB` "$10 Unlimited Talk & Text + 1GB" ($10.00, 30 days) on PWG 511,
  active (`plans:load database/data/ecomobile-plans.json`). The portal does not read BSS plans yet.
- **PWG billing codes and plans live: Dec 4 2026.** Migration `create_carrier_billing_codes` ran; 10 PWG billing codes
  loaded (`billing-codes:load`), PWG plans 511 (G01POOL500) and 888 Suspend Plan (M04SUSPEND) loaded (`carrier-plans:load`).
- **Plans live: Dec 4 2026.** Migration `create_plan_tables` ran (first run failed on a too-narrow column and was
  fixed in `a99114a`); Plans, Tax rules and Service area pages work. No plans, tax rules or ZIPs loaded yet.
- **Staff site live: Dec 3 2026.** First admin account created with `staff:create`; sign-in with two-factor works.
  `SESSION_SECURE_COOKIE=true` in `.env`.
- **First live PWG call from the BSS: Dec 3 2026**, `QuerySIM` on a SIM in hand → success (status available, activation
  eligible, Wi-Fi Calling eligible). The server's IP, the PWG login and the adapter work.

## NGINX (ea-nginx) in front of Apache

- cPanel's NGINX caching is **OFF for the whole server** since Dec 3 2026 (`ea-nginx cache --system --enabled=0`; the
  defaults kept 200/301/302 for 60 min and served stale copies on errors). `portaladmin` and `clawadmin` had their own
  "enabled: true" and were reset to follow the server; `bssadmin` is explicitly off. The portal was checked afterwards.
  Undo: `ea-nginx cache --system --reset` (server) or `ea-nginx cache <user> --enabled=1` (one account).
- NGINX itself stays (static files, connections, HTTP/2). Every BSS answer also sends `Cache-Control: no-store, private`.
