# BSS API v1 for the dealer portal

Dec 8 2026 (step 6 of docs/portal-activation-spec.md). The portal keeps dealer screens and dealer money (balance,
charges, holds, refunds, commissions); the BSS keeps customers, lines, carriers, plans, inventory and the order engine.
Base URL `https://bss.ecomobile.com/api/v1`. Answers are JSON in neutral words: networks (`tmo`, `att`, `vzw`), plan
codes, never an aggregator's name.

## Signing (every request)

One key per calling system (Settings → Integrations → API clients; the secret is shown once). Headers:
`X-Key-Id`, `X-Timestamp` (Unix seconds, within 5 minutes), `X-Signature` = hex HMAC-SHA256 with the secret of
`timestamp \n METHOD \n /api/v1/path?query \n sha256(raw body)`. A signature is accepted once. Each key can be
limited to the caller's server IP addresses (Settings → Integrations → API clients → Allowed from); from any other
address the key is refused (401). See
`app/Channels/Signature.php`. Unsigned or wrong: 401.

## Errors

`{"error": {"code": "...", "message": "...", "fields": {"lines.0.iccid": "..."}}}`. Codes: `invalid` (422, fix and
send again), `refused` (422 for an order: nothing was activated or charged; 502 for a top-up the network refused),
`not_found` (404), `in_progress` (409: the same reference is still running; ask again), `unauthorized` (401),
`unavailable` (503: the line could not be reached; nothing was done; the same reference may be sent again).

## Checks (read-only)

- `POST /checks/sim` `{network, iccid}` → `{ok, message}`
- `POST /checks/port` `{network, number, iccid?}` → `{ok, message}`
- `POST /checks/device` `{network, imei}` → `{ok, message, device: {make, model, esim, wifi_calling, volte, technology}}`
  (does the phone work on the network; eSIM support).

## Orders

`POST /orders`: every line is checked at once (SIM, port eligibility; one order at a time across all callers). If all
pass, the answer is **202** with the order `queued`, and the lines are activated right after; follow them with
`GET /orders/{id}` or `GET /orders?status=unfinished`. A refusal is still 422 with nothing kept.

```json
{
  "reference": "your own order id (unique; the same reference again returns the first answer)",
  "dealer": "your store id (kept on a new account for commissions)",
  "user": "your employee id (optional, kept in the order history)",
  "paid": true,
  "customer": {"first_name": "", "last_name": "", "email": "", "phone": "", "address1": "", "address2": "",
               "city": "", "state": "FL", "zip": "33101", "address_as_entered": false},
  "lines": [{
    "network": "tmo", "plan": "ECO-1GB", "esim": false, "iccid": "8901…", "imei": "", "wifi_calling": true,
    "type": "new"
  }, {
    "network": "tmo", "plan": "ECO-1GB", "iccid": "8901…", "type": "port",
    "port": {"number": "3055550123", "account": "998877", "pin": "4321", "same_as_customer": true,
             "first_name": "", "last_name": "", "address1": "", "address2": "", "city": "", "state": "", "zip": "",
             "authorized_by": ""}
  }]
}
```

Wi-Fi Calling's 911 address is the customer's service address. Add a line: send `"account": "1000001"` (account numbers are digits only; the old `EM1000001` form is still accepted) (an active account) instead of `customer`. eSIM: `"esim": true` with the
IMEI; the BSS takes the next free eSIM. Every line is checked before anything is created: if one fails, the answer is
422 `refused` with the line's field, and nothing is kept (fix it and send again, same reference allowed).

Answer 202 `{"order": {...}}`: `id`, `reference`, `kind` (new / add), `status` (queued, processing, done, waiting, partial,
failed), `message`, `customer` (`account`, `status`), `lines[]` (`line_no`, `status` = active, waiting, port_pending,
checking, failed, cancelled; `network`, `plan`, `retail_cents`, `esim`, `iccid`, `number`, `port_number`,
`wifi_calling`, `message`). Lines that are `checking` or `waiting` are finished by the BSS order watch; read the order
again to follow them.

- `GET /orders/{id}` and `GET /orders?reference=...` → `{"order": {...}}` (only your own orders).
- `GET /orders?status=unfinished[&updated_since=ISO-8601]` → `{"orders": [...]}`: your orders still queued, processing or
  waiting, or with lines checking, waiting or port_pending (up to 100, newest first). One call for your watch job.

Charging: charge the dealer only for lines that are `active`, `waiting` or `port_pending` (hold for a port). A line that
is `failed` or `cancelled` was never activated or charged by the BSS; a `cancelled` line was given up by the order
watch (72 h): refund the dealer as today. Plans: `plan` may be the BSS code (e.g. ECO-1GB) or your own plan ID when it
is set on the BSS plan (Plans → plan → Dealer portal plan ID; `GET /plans` shows `portal_plan_id`).

## Lines

- `GET /lines/{number}` → `{"line": {enrollment_id, legacy_enrollment_id, number, former_number, status, network, plan,
  plan_name, paid_through, hotlined, wifi_calling, iccid, imei, account, activated_at, port: {status, message}, attention}}`
  - `enrollment_id`: the line's permanent BSS ID, `EN` + 7 digits (e.g. EN1000001). Set when the line is created; never
    changes on a number change, SIM swap, eSIM re-issue, plan change or move to another account. Key lines on it.
  - `legacy_enrollment_id`: the earlier activation system's ID for lines that came from it (e.g. A123237), else null.
  - `former_number`: for a past line whose number went to another line, the number it had; else null.
- `GET /lines/by-enrollment/{id}` (`EN…` or the earlier system's ID) and `GET /lines/by-sim/{iccid}` → the same answer.
  A line the BSS does not have yet but the earlier system does is copied into the BSS first, so it has its
  `enrollment_id` from then on. 404 `not_found` when neither has it.
- `POST /lines/{number}/top-up` `{reference, amount_cents?, plan?}` (paid by you). The money goes into the **account
  wallet** (docs/accounts-design.md):
  - `amount_cents` only: credited. An active line renews by itself at its renewal date from the wallet; a line waiting
    for payment or suspended comes back now if the wallet holds its price (`applied: true`), otherwise the money waits.
  - `plan`: apply that plan now (renew if it is the line's plan, otherwise change plan from today; restore a suspended
    line). Without `amount_cents`, what the wallet is short of the plan's price is taken as paid.
  - The same reference again returns the first answer (never credited twice).
  → `{ok, applied, message, wallet_cents, line}`; 502 when the network refused (the money stays in the wallet).
- `GET /lines/{number}/esim?reason=…&user=…` → `{"esim": {number, iccid, activation_code, smdp_address, matching_id,
  qr_svg}}`: the eSIM's QR data to show the customer (logged with who and why; never cached).
- `POST /lines/{number}/port/fix` `{account?, pin?, first_name, last_name, address1, address2, city, state, zip,
  authorized_by?}`: corrected details for an open port-in (account and PIN only when they change).
- `POST /lines/{number}/port/cancel` `{reason}`: cancels an open port-in; the number stays with the old carrier.
- `GET /accounts/{account}` → `{"account": {account, status, type, name, business_name, wallet_cents, autopay,
  lines: [line fields + renewal_cents]}}`. `renewal_cents`: the next period's price with the multi-line discount and tax.

Orders: `customer.email` and `customer.phone` are optional. `dealer` and `store` are kept on a new account (commissions).
Paid orders credit each line's payment to the account wallet and take its first period when the plan starts; a line
that does not activate takes nothing.

### Customers still on the earlier system (bridge, Dec 8 2026)

Until every customer is moved, the BSS answers for customers that the earlier activation system still runs (and for
numbers not loaded into the BSS yet) by asking that system: the same endpoints, the same fields, no new names.

- `GET /lines/{number}`: the line fields above, plus `balance_cents` (money on the line), `renewal_cents` (the plan's
  price) and `family` (`{main, is_main, members?}` or null). `status` can also be `unknown`. `plan` is null when the
  line is not in the BSS yet; `plan_name` is always given.
- `POST /lines/{number}/top-up`: send `amount_cents` (a plan change is not available for these lines yet). A line
  waiting for its first top-up takes it itself; a family member's renewal goes to the family's main line (the answer
  says so). Only a line waiting for its first top-up, active or suspended can be topped up; a line whose service ended is
  refused (422). `wallet_cents` is the line's balance. 502 with `"unknown": true` = no clear answer: look the line up
  before sending money again under a new reference.
- `GET /lines/{number}/esim`, `POST /lines/{number}/port/fix`, `POST /lines/{number}/port/cancel`: as above.
- Orders: when new lines of a network are created through the earlier system, `POST /orders` works the same (202
  queued, then follow the order). Differences: `customer.email` is required; a port line should send
  `port.carrier` (the old provider's name); Add a Line takes `account` as an EM account number **or** the phone number
  or enrollment ID of an active account on the earlier system. The checks run on the earlier system before anything is
  created (same 422 "refused" with fields). Lines finish by themselves (status waiting → active); the number arrives when
  the line starts.

## Plans (one place: the BSS; docs/plans-central.md)

- `GET /plans/sync` → `{version, generated_at, plans: [...]}` with an `ETag` header: every plan (active, hidden, retired)
  with every shared detail (`code`, `portal_plan_id`, `legacy_plan_code`, `name`, `description`, `summary`, `allowances`,
  `cycle`, `price_cents`, `price_cents_by_state`, `tax`, `line_discounts_cents`, `networks`, `states`, `channels`, `sim`,
  `status`, `changed_at`, `short_name` ("1GB", "No data", "Unlimited"), `sale` ({new, port_in}), ...). Keep your own copy; ask every few minutes with `If-None-Match: <ETag>` (304 = no change).
  Your **Resync from BSS** button asks without it and replaces the copy.
  The same answer has `addons`: data top-ups and add-ons (bought on top of a line's plan; never start a line): `code`,
  `name`, `description`, `short_name`, `data_mb`, `validity` ({type: period} = until the line's plan period ends, or
  {type: days, days}), `price_cents`, `tax`, `networks`, `states`, `channels`, `status`, `display_order`,
  `legacy_plan_code` (the current activation system's top-up code), `changed_at`.
  Plans also carry `bundled_addons` ([{code, given: activation_renewal | activation}]): top-ups bundled in the plan, free
  (e.g. unlimited international calling). Add-ons carry `type`: data, ild, insurance, feature, topup, addon (and `ild_kind`
  unlimited / paygo / promo for ILD).
- `POST /lines/{number}/top-ups` `{reference, addon}`: a top-up the caller was paid for (lines on the earlier system for
  now). Free top-ups (payment skipped) are given by EcoMobile staff only.
- `GET /plans?channel=&state=&zip=&network=&sim=&carrier=` → what can be sold there now; `GET /plans/{code}` → one plan.

## Not yet

Webhooks to the portal (poll `GET /orders?status=unfinished` meanwhile), line changes (SIM, number, address, Wi-Fi
Calling, voicemail), usage, a price quote with taxes, family plans, autopay.
