# Dealer portal activation flow: spec to copy into the BSS

Owner, Dec 8 2026: the dealer portal's activation flows, interfaces and order queue (built Nov 24 – Dec 8 2026) are to
be copied into the BSS. Source: dealer portal `release/3.20` (study Dec 8 2026, read-only). Staff-only document.
The full study text is kept below the plan.

## BSS plan (side by side)

| Portal piece | BSS today | In the BSS |
|---|---|---|
| New activation: 1 customer, 1–10 lines; per line network, plan, SIM / eSIM, new number / port, Wi-Fi Calling ON/OFF | one line per form (Activate a line) | copy: multi-line order page, same fields, help texts, live checks (SIM, IMEI, port), USPS, totals, save as draft |
| Add a line (find Active account by number) | Add a line on the customer page | copy: find by number / account number |
| Order + order lines, `lock_key` unique (SIM or port number) | lines only | copy: `orders`, `order_lines` (statuses pending, active, waiting, port_pending, failed, checking, finishing, cancelled; order processing / done / waiting / partial / failed), drafts |
| Step sequence: lock, guard, pre-checks (SIM, IMEI, port), create, per line result, top-up, Wi-Fi Calling OFF→ON, MDN | LineService::activate (SIM check, activate on plan 999, top-up → plan, E911) | copy the sequence; carrier steps through the BSS (PWG); "create customer" and "add_wallet" become BSS records + PWG Activate / plan purchase |
| Single-flight gate (one order at a time), no fixed pauses | per line calls | copy: one carrier call at a time per carrier (PWG 8 tps shared) |
| Unanswered create → checking, recheck every minute for 15 min | "No answer" attention on the line | copy |
| LineWatch (waiting for MDN / Dispatched, alerts at 60 min, give up at 72 h: debit, inactive, refund) | none | copy as BSS line watch (give-up: cancel line + PWG Disconnect; dealer refund stays in the portal via webhook) |
| Order queue page (chips, search, range, resume / cancel / view, check enrollment, reconcile, release SIM hold) | Lines list | copy |
| Port-in within activation, hold, resolution, fix link, auto-cancel 30 days | ✅ port-ins (Dec 8) | align wording and resolution codes (8A, 6A, 6P) with the portal; dealer hold stays in the portal |
| Bulk activation (up to 5,000 lines, batches, check, worker, QR sheet) | none | copy after single orders |
| eSIM QR pop-up (QR, ICCID, MDN, activation code, steps, print) | none | copy with PWG GetESIMProfile |
| Guards: rate limits, daily limits, catalog, balance, service switches, Turnstile | none | BSS: rate limits, service switches per carrier, plan offered in the state; dealer balance, catalogs and limits stay in the portal (the portal checks before it calls the BSS API) |
| Dealer emails (port completed / resolution / cancelled / expired), alerts to EcoMobile | none | notices workstream |

Build order: (1) orders + order lines + multi-line New activation page and Add a line; (2) the step engine (gate,
pre-checks, checking / rechecks, line watch); (3) order queue page; (4) eSIM QR; (5) bulk activation; (6) the same
engine behind the BSS API for the portal.

