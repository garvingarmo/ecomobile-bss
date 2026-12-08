# Security: how the BSS keeps to the EcoMobile security standard

The standard for every EcoMobile project is `docs/security-standard.md` in the dealer portal repository
(`garvingarmo/dealerportal`, owner Dec 6 2026: "Fix everything and make safer now for all work done ... Let's unify and
keep safe and consistent."). This file says how the BSS meets each part and what is still open. Never put secrets here.

Review of Dec 6 2026. **Done** = in the code and tested; **server** = the owner checks or changes it on the server;
**open** = still to do.

## 1. Who runs what on the server

| Rule | BSS |
|---|---|
| The owner runs every server command; dry run first, then go | Done: every change is shown as a dry run (`migrate --pretend`, loaders without `--apply`) |
| GitHub only through a restricted key | Done: `github-bss-deploy` can run only `bin/bss-pull.sh` (fast-forward; refuses migrations, new packages and changed files). Its `authorized_keys` line is `restrict,command="/home/bssadmin/bin/bss-pull.sh" ... github-bss-deploy` (Dec 6; tested with an update run) |
| No full shell, no root key in GitHub | Done |

## 2. Accounts and separation

| Rule | BSS |
|---|---|
| Own Unix account | Done: `bssadmin` |
| Own database user, rights on its own database only | Done (checked Dec 6): the BSS uses `bssadmin_bss`, with rights on `bssadmin_bss` only; only it and the cPanel account `bssadmin` can reach that database; `portaladmin` has no rights on it. The portal reaches the BSS only through its API (`routes/api.php`). Separate: the portal's account still has an old database `portaladmin_ecomobilebss` (not used by the BSS): to remove once confirmed unused |
| `.env` mode 600, owned by bssadmin, not in git | Done (checked Dec 6: `-rw------- bssadmin`) |
| `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=info`, logs 640 | Done (checked Dec 6). New log files are created 640 (`config/logging.php`); the Dec 4 file was 644: chmod once |

## 3. Secrets

| Rule | BSS |
|---|---|
| Secrets only in `.env` / GitHub secrets / encrypted in the database | Done. Owner decision Dec 6 2026 (differs from the security standard, which keeps secrets out of the database and web UI): integration keys can be entered in Settings → Integrations. They are encrypted with APP_KEY (`integrations.secrets`), write-only (the page shows only "Set (N characters)"), each save needs the authenticator code and a reason, history and logs keep only the length, the cache keeps them encrypted. A key entered there overrides `.env`; Remove falls back to `.env`. API client secrets are made there too and shown once (no-store page). If APP_KEY changes, re-enter the keys (the BSS falls back to `.env` and logs an error). The Telispire password is changed by the BSS on the 1st of every month (Telispire locks it after 30 days) and kept the same way (docs/telispire-api.md) |
| Logs mask secrets and customer secrets | Done: the carrier call log masks logins, PUKs, PINs (`App\Suppliers\CallLog::mask`); the full answer is kept encrypted and shown only with a logged reason; the account PIN is encrypted and shown only with a logged reason; staff passwords hashed, two-factor secrets encrypted |

## 4. Customer and dealer data

| Rule | BSS |
|---|---|
| Staff-only pages | Done: the BSS is a staff site (password + two-factor, roles); its API is signed per client |
| Vendor names never reach dealers or customers | Done: API answers use neutral words (`handled_by`: `bss` or `current`, changed Dec 6 from the vendor's name); aggregator names only on staff pages |
| SIM codes, PINs, PUKs | Done: shown only to staff with a reason, every look logged (`sensitive_access`) |

## 5. Every form and API

| Rule | BSS |
|---|---|
| Turnstile on sign-in | Done (Dec 6), on when `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` are set; action `staff_login` and hostname checked; missing keys or Cloudflare unreachable are logged as errors. **Server**: add the keys, the widget must allow `bss.ecomobile.com` |
| Rate limits | Done: sign-in and two-factor (per email + IP, Settings → Security), API (`throttle:api`), SIM lookup and SIM codes, line actions |
| CSRF; session renewed at sign-in, ended on password change | Done: Laravel CSRF; session renewed at sign-in; a password change ends the account's other sessions (Dec 6) and forgets remembered computers |
| Input validated by format; bound SQL; escaped output and XML | Done: MDN, ICCID, IMEI, ZIP checked before any carrier call; raw SQL only with fixed text or bound values; Blade escapes; PWG XML built with escaping |
| TLS checking on outgoing calls | Done for 321, Google, Cloudflare and APEX. **Exception**: PWG's API certificate does not verify (accepted by the owner Dec 3 2026: PWG accepts only the server's registered IP); `SUPPLIER_PWG_VERIFY_TLS=true` turns it on once PWG fixes it. To ask PWG |
| Security headers | Done (Dec 6, `App\Http\Middleware\SecurityHeaders`): HSTS over HTTPS, nosniff, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, a CSP with `frame-ancestors 'none'` and **no inline scripts** (page scripts in `public/js/staff.js`, confirmations as `data-confirm`; a test keeps inline scripts out). Google Maps / Places addresses as Google documents them for its Maps JavaScript (incl. `'unsafe-eval'` and `blob:`). Inline styles are still allowed |

## 6. Software

| Rule | BSS |
|---|---|
| `composer audit` clean | Done Dec 6: no advisories. `npm`: no front-end build is used (no lock file) |
| Supported PHP | Done: PHP 8.5 on the server, tests on 8.3 and 8.5 |
| Mock modes fail closed in production | Done (Dec 6): in production a carrier that is live or sandbox never answers from the fake adapter; set `SUPPLIER_<CODE>_DRIVER=live` |

## 7. Watching and recovery

| Rule | BSS |
|---|---|
| Daily security alert | Done in the BSS (Dec 6): `php artisan security:digest` (read-only; last 24 hours: refused sign-ins, Turnstile refusals or missing keys, looks at SIM codes / PINs, settings and carrier changes, urgent line alerts; exit code 1 = needs a look). **Open**: call it from `ops/ecomobile-alert.sh` (portal repository) as bssadmin |
| Backups off the server | Covered by WHM's daily account backups (the `bssadmin` account and its database) to Google Cloud Storage |
| Cloudflare proxy | **Open**: the standard puts the BSS behind Cloudflare after the portal, one site at a time |

## Server checks (read-only; the owner runs them)

```
# Deploy key: the line must start with restrict,command= (key body masked)
sed -E 's/(ssh-(ed25519|rsa)) [A-Za-z0-9+\/=]+/\1 <key>/' /home/bssadmin/.ssh/authorized_keys

# .env owner and mode (expect -rw------- bssadmin bssadmin), and the non-secret production settings
ls -l /home/bssadmin/bss/.env
grep -E '^(APP_ENV|APP_DEBUG|LOG_LEVEL|SESSION_SECURE_COOKIE)=' /home/bssadmin/bss/.env

# Log files (expect -rw-r----- or stricter)
ls -l /home/bssadmin/bss/storage/logs/ | head

# Which database users have rights on the BSS database, and which user the BSS uses (user name only)
mysql -e "SELECT User, Host, Db FROM mysql.db WHERE Db LIKE 'bssadmin\_%'"
grep -E '^DB_(DATABASE|USERNAME)=' /home/bssadmin/bss/.env
```

- API clients (Dec 8 2026): each key can be limited to its caller's IP addresses (single or CIDR ranges); a key used from another address is refused and logged. Set the dealer portal's server IP on the `portal` client.
