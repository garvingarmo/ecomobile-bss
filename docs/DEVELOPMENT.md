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
| `app/Suppliers/Fake/FakeSupplier.php` | The test aggregator. |
| `app/Suppliers/CallLog.php` | Writes every aggregator call to `supplier_calls`, masked, never with keys. |
| `app/Channels/Signature.php` | How the portal and the customer sites sign calls to the BSS API. |
| `app/Http/Middleware/VerifyChannelSignature.php` | Checks the signature, the 5-minute window and refuses replays. |
| `routes/api.php` | The BSS API, `/api/v1/...`. `GET /api/v1/ping` checks a channel's key. `/up` is the health check. |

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

Rate limiting toward the aggregators, the Google Cloud deploy, staff sign-in, and every business module (see
`docs/components.md`).
