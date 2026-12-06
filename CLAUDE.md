# EcoMobile BSS/OSS: rules for every Claude session

Laravel 13, **PHP 8.5** on the server (code stays compatible with 8.3; tests run on both), MySQL / MariaDB, Redis.
Runs on EcoMobile's GoDaddy VPS (cPanel, AlmaLinux 9) for now; moves to Google Cloud later (decisions 23–24). EcoMobile is a prepaid wireless
brand (MVNO) sold through dealers. This system is EcoMobile's own BSS/OSS. The dealer portal
(`garvingarmo/dealerportal`), My Account and the self-activation sites call its API; it calls the aggregators.

Start every session by reading this file, `docs/decisions.md`, `docs/components.md`, `docs/access-control.md`,
`docs/carrier-structure.md` and `docs/plan-structure.md`. Local setup and layout:
`docs/DEVELOPMENT.md`. Questions for 321: `docs/321-checklist.md`.

## The picture

```
Portal / My Account / self-activation ─► EcoMobile BSS ─► 321 Communications (MVNA, own BSS) ─► T-Mobile
                                                       └► later: PWG (T-Mobile), BlueConnects (AT&T) directly
```

Existing lines stay on Telgoo5 (formerly VCare), reached by the portal directly; moving them is a later decision.

## Security rules (never break these)

- **EcoMobile security standard** (owner, Dec 6 2026: one standard for every project): `SECURITY.md` says how the BSS
  keeps to it and what is still open. Read it before changing sign-in, the API, carrier calls, logs or the server.
- Never ask the owner to paste secrets (keys, passwords, tokens) in chat. Never print credentials or secret values in
  commands, output or logs. Secrets live in the server's `.env` (mode 600, owned by bssadmin; set with
  `tools/env-set.php`), GitHub secrets, and (owner, Dec 6 2026) integration keys entered in Settings → Integrations:
  encrypted with APP_KEY in `integrations.secrets`, write-only (never shown again), authenticator code for each save,
  logged with only their length. Google Secret Manager once the BSS moves to Google Cloud.
- Aggregator API keys (e.g. 321's `client-api-key`) are never in code, git, chat or logs.
- **Confidential names**: "Telgoo5", "VCare" and the aggregator names (PWG, BlueConnects, 321, APEX) never appear in anything a
  dealer or customer can see (API messages meant for them, emails, SMS, downloads). Dealers see only the network
  (T-Mobile, AT&T). Staff pages may name them.
- No outside or personal email addresses in code.
- No model identifiers in commits, code or anything pushed.

## How changes reach the servers

- **The BSS updates itself** (owner, Dec 4 2026, like the portal's likeprod): after a push to `main` passes the tests,
  `.github/workflows/deploy.yml` runs `ops/deploy/bss-pull.sh` on the server (forced command, fast-forward only). Check the
  run (`gh api repos/garvingarmo/ecomobile-bss/actions/runs?branch=main`) instead of asking the owner to pull.
  An update with a migration or composer change is **refused** by the script: the owner runs it (pull, `migrate
  --pretend`, `--force`), so keep migrations in their own push and tell the owner. Setup and failures: docs/DEPLOY.md.
- Table changes are Laravel migrations. Show `php artisan migrate --pretend` (the dry run) to the owner before
  running them on a shared environment.
- **Every server command given to the owner starts with `cd /home/bssadmin/bss &&`** (owner, Dec 4 2026: a terminal
  left in another site's folder made the commands fail). With `&&`, nothing runs if the folder can't be entered. Example:
  `cd /home/bssadmin/bss && runuser -u bssadmin -- env HOME=/home/bssadmin /opt/cpanel/ea-php85/root/usr/bin/php artisan bss:health`
- Work on a feature branch from `main`; merge to `main` when the owner agrees. Push with retries.
- Commit messages end with:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: <this session's link>
  ```

## Rules for aggregator calls

- Every aggregator call goes through its adapter behind one supplier interface (activate, port in, suspend, restore,
  deactivate, change plan / product, adjust balance, usage, E911, notifications). Adapters return plain,
  aggregator-neutral results.
- Every request carries a unique `transaction-id`, kept in the log with the result.
- HTTP 200 can still be a failure: check `data.error` and every `result[].status` (SUCCESS / WARNING / ERROR).
- **Never blindly retry a state-changing call** (activation, porting, products, balances). After a timeout, look up
  the line's real state first. Queries may be retried.
- Stay under each aggregator's rate limit. No fixed pauses: each call goes as soon as the limit allows.
- All aggregator calls leave from the static Cloud NAT IP the aggregators allow-list.
- Log every call: the request masked and never with our login; the answer masked in `response` and **in full, encrypted**
  (APP_KEY) in `response_full` (owner, Dec 3 2026: keep all information returned). Never show `response_full` in lists.

## Routing rules (owner, Dec 3 2026)

- **Physical SIM: the SIM decides** the aggregator (inventory, loaded from each aggregator's SIM files).
- **eSIM: the plan decides** (each plan's "eSIM goes to" setting per network). The next free eSIM of that aggregator is
  reserved in one locked step; success → used, failure → back to stock, refused by the aggregator → "check".
- A plan can be carried by several aggregators (one plan code per aggregator). Plan changes and renewals stay on the
  line's aggregator.
- Dealer wallet, catalog dealer cost and commissions stay in the portal.

## Conventions

- Money in integer cents; balances come from an append-only ledger, never edited in place.
- Times stored in UTC.
- Check PHP with `php -l`; run the tests before every push. Say what was not tested.

## Staff site look (owner, Dec 4 2026: one consistent look, side menu, mobile friendly)

- **Side menu**: `app/Staff/Menu.php`, grouped (Overview, SIMs, Catalog, Carriers, System). A new page is one line there
  (label, route, roles). On phones it opens from the Menu button.
- **Every page** uses the same parts (`resources/views/components`): `x-head` (back link or tabs, title + status, a
  labelled details line, description, actions on the right), `x-section` (each block is a card; tables sit in a
  `flush` section inside `.table-scroll`), `x-status` (one colour per meaning, `Fmt::tone`), `x-facts` (label / value
  pairs lined up, 1 or 2 columns), `x-reason` (every change: a labelled Reason field), `x-tab`, `x-pager`.
- Forms: `.form-grid` + `.field`; checkboxes in `.checks` (`.grid-checks` to line them up); the form ends in
  `.form-foot` (Reason + one filled button). Filled button = the main action; `ghost` = secondary; `.sm` in table rows.
- Words and numbers through `App\Support\Fmt` (in Blade: `Fmt::`): money, data (1 GB, 30,000 MB), dates, allowance in
  plain words, status labels. No raw keys (snake_case) or symbols on screen.
- Before pushing a page change: screenshot it at desktop and at 390 px wide; nothing may scroll sideways on a phone
  (tables scroll inside their card).

