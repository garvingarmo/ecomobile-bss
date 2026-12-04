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

- Never ask the owner to paste secrets (keys, passwords, tokens) in chat. Never print credentials or secret values in
  commands, output or logs. Secrets live only in Google Secret Manager.
- Aggregator API keys (e.g. 321's `client-api-key`) are never in code, git, chat or logs.
- **Confidential names**: "Telgoo5", "VCare" and the aggregator names (PWG, BlueConnects, 321) never appear in anything a
  dealer or customer can see (API messages meant for them, emails, SMS, downloads). Dealers see only the network
  (T-Mobile, AT&T). Staff pages may name them.
- No outside or personal email addresses in code.
- No model identifiers in commits, code or anything pushed.

## How changes reach the servers

- The owner approves every production change. Deploys run from GitHub Actions; production waits for approval.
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
