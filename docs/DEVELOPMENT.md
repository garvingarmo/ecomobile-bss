# Development

## Run it locally

```
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate        # SQLite by default (database/database.sqlite)
php artisan test
```

Aggregators run on the **fake** driver unless `SUPPLIER_<code>_DRIVER=live` (see `config/suppliers.php`). The fake
answers like the aggregator without calling it: an ICCID ending in `0000` is refused, one ending in `9999` gets no
answer, plan code `WARN` succeeds with a warning.

## Layout

| Where | What |
|---|---|
| `app/Suppliers/Supplier.php` | The interface every aggregator adapter provides. Results are `SupplierResult` with an `Outcome`: success, warning, failed, unknown. |
| `app/Suppliers/ThreeTwoOne/` | 321's API v1: `Client` (headers, transaction-id, error rules, retries for queries only, call log) and `ThreeTwoOneSupplier`. Operations whose request is not confirmed from 321's Swagger throw `NotConfirmedYet`. |
| `app/Suppliers/Pwg/` | PWG's XML API (PWG API doc 10/23/2023): `Client` (session, failure / warning rules, retries for queries only, call log without login or PUKs) and `PwgSupplier`. Built so far: `QuerySIM` (SIM status) and `GetServiceInfo` (line, plan, expiry, balances). |
| `app/Suppliers/Fake/FakeSupplier.php` | The test aggregator. |
| `app/Suppliers/CallLog.php` | Writes every aggregator call to `supplier_calls`, masked, never with keys. |
| `app/Channels/Signature.php` | How the portal and the customer sites sign calls to the BSS API. |
| `app/Http/Middleware/VerifyChannelSignature.php` | Checks the signature, the 5-minute window and refuses replays. |
| `routes/api.php` | The BSS API, `/api/v1/...`. `GET /api/v1/ping` checks a channel's key; `GET /api/v1/sims/{iccid}` is the SIM look-up for SIM validation. `/up` is the health check. |
| `app/Inventory/SimInventory.php` | SIM / eSIM look-up and routing (`handled_by`: bss or telgoo5), reserve, next free eSIM, used, release, check, restock, void. Every change is a conditional UPDATE (two orders can never take the same SIM) and is logged in `sim_events`. |
| `app/Inventory/SimImporter.php` | Reads an aggregator's SIM / eSIM CSV. Only the ICCID and the eSIM activation code are read; PUK, Ki and every other column are ignored. |

## Importing an aggregator's SIM file

```
php artisan sims:import sims.csv --supplier=321 --type=physical                      # dry run: counts, problems
php artisan sims:import sims.csv --supplier=321 --type=physical --apply --reference=PO-1001 --by="Name"
```

- `--supplier`: 321, pwg or bc (`config/suppliers.php` gives the network and who activates it).
- `--type`: physical or esim. An eSIM file needs an activation code column (LPA), or SM-DP+ address and matching ID
  columns (the code is then built as `LPA:1$<smdp>$<matching id>`). Activation codes are stored encrypted.
- Columns are guessed from the header (ICCID / SIM / Serial ...); name them with `--iccid-column`, `--code-column`,
  `--smdp-column`, `--matching-column` if needed.
- Comma, tab, semicolon or pipe separated: detected from the header line. SKU and IMSI are kept when present
  (`--sku-column`, `--imsi-column`). PIN1/2 and PUK1/2 are kept encrypted on the SIM (for the team, see `sim:codes`);
  Ki, OPc and other columns are never stored.
- PWG files (Dec 3 2026): tab separated, `sku  imsi  sim  pin1  puk1  pin2  puk2`; `sim` is the ICCID.
- An ICCID with or without its last (check) digit is the same SIM: already-imported SIMs are skipped either way.

## Checking an aggregator from the server (read-only)

```
php artisan supplier:lookup pwg sim  <ICCID>         # SIM status at PWG
php artisan supplier:lookup pwg line <phone number>  # line, plan, expiry, balances
```

Changes nothing. Needs `SUPPLIER_PWG_DRIVER=live` and the PWG login in `.env`. A SIM answer shows its PUKs (staff tool).
For a SIM's codes with an access record, use `sim:codes` (below).

## The staff site (bss.ecomobile.com)

Sign-in: email + password, then a 6-digit code from an authenticator app (set up at the first sign-in), then a new
password on the first sign-in. Roles: admin (everything, incl. full aggregator answers), csr (look-ups, SIM codes,
inventory and call log), inventory (inventory incl. import, look-ups). Pages: Home, SIM lookup, SIM codes (recorded),
Inventory (search, totals, batches, import with dry run), Call log (masked; full answer for admin, recorded), Health.

```
php artisan staff:create name@ecomobile.com "Full Name" --role=admin   # temporary password to a private file
php artisan staff:create name@ecomobile.com --reset-password           # new temporary password
php artisan staff:create name@ecomobile.com --reset-2fa                # new phone: set up two-factor again
php artisan staff:create name@ecomobile.com --disable                  # switch off (--enable to switch on)
```

## Carriers and the request queue

- `php artisan carriers:setup` (dry run) / `--apply`: creates the carrier records (PWG, 321, BlueConnects) from their API
  documents; never changes a record that exists. Then edited on the staff site (Carriers).
- Every carrier request goes through `App\Carriers\RequestQueue::submit()`: stored first, sent when the carrier is live
  / sandbox and reachable, in order per `sequence_key`, under the rate limit. A change with no answer becomes
  **unclear** and is never resent automatically (staff: Queue → resend / mark done / cancel).
- Circuit breaker: after `breaker_failures` no-answers in a row the carrier is marked down; tried again after
  `breaker_retry_seconds`.
- The scheduler (cron, every minute) runs the queue tick and a queue worker (`queue:work --stop-when-empty`), so no
  resident process is needed on cPanel.

## Giving a system access to the API

```
php artisan channel:create portal "Dealer portal"
```

The key ID and secret are written to `storage/app/private/channel-portal.secret` (mode 600), never printed. Move them
to the calling system's secret store, then delete the file. `--rotate` gives an existing channel a new secret.

## Signing a request (what the portal does)

Headers `X-Key-Id`, `X-Timestamp` (Unix seconds), `X-Signature` = hex HMAC-SHA256 with the channel's secret of:

```
<timestamp>\n<METHOD>\n<path with query>\n<hex SHA-256 of the raw body>
```

## Not built yet

Rate limiting toward the aggregators, the Google Cloud deploy, a staff page for managing staff accounts (command for
now), SIM assignment to dealers, and the other business modules (see `docs/components.md`).
