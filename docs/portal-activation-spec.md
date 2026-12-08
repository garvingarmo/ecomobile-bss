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

Build order: (1) ✅ Dec 8 2026: orders + order lines + multi-line New activation page and Add a line (/activation, /activation/add-line, /orders/{id}); (2) ✅ Dec 8 2026: the step engine (gate,
pre-checks, checking / rechecks, order watch: `orders:watch`); (3) ✅ Dec 8 2026: order queue page (/orders), saved orders, Release SIM hold; (4) ✅ Dec 8 2026: eSIM QR (printable, from the activation code in inventory, every look logged); (5) bulk activation; (6) ✅ Dec 8 2026 (first part): the same
engine behind the BSS API for the portal (docs/api-v1.md). Step 5 (bulk) skipped: the portal's bulk runner calls the API per line.

## Study: how the portal works today (release/3.20)

### Entry points
| Page | Route | Who | Notes |
|---|---|---|---|
| New activation | GET `activation` | dealer with the menu item | 1 customer, 1–10 lines; per line network, plan, SIM / eSIM, new / port. `?resume=`, `?order=`, `?prefill=` (lapsed renewal) |
| Add a line | GET `activation/add-line` + POST `activation/account` (30/min) | dealer | finds an Active account by MDN or enrollment ID; setting `add_line_scope` any / own |
| Live checks | POST `activation/check` (60/min) | dealer | `what` = sim / imei / port (+ zip) |
| Submit | POST `activation/submit` (10/min) + Turnstile | dealer | |
| ZIP city / USPS | POST `activation/zip-city`, `activation/address` | dealer | |
| Save draft | POST `activation/save` | dealer | port PINs never saved |
| Order queue | GET `activation/queue`, POST `…/{id}/cancel` | dealer (scoped) | |
| Order JSON | GET `activation/order/{id}` | owner, downline, MVNO | polling |
| Check enrollment | POST `activation/line/{id}/recheck` (20/min) | dealer | |
| Release SIM hold / Reconcile | POST `…/release`, `…/reconcile` | MVNO | |
| Port-in queue | `activation/ports` (+ check, details, reveal, update, cancel; settle MVNO) | dealer, MVNO | |
| Port fix (email link) | `port-fix/{id}` signed, 30 days | dealer | |
| Bulk activation | `bulk-activation` (+ plans, template, check, start, runs, state, delete, inputs, csv, qr) | MVNO | |
| Needs your attention | `attention/line/{id}` (+ check) | dashboard | |
| Reconnect & renew | `topupRTR/reconnect` | dealer | hands off to a prefilled New activation / Add a line |

**New activation form.** Customer: first_name (req, 50), last_name (req, 50), email (req, email, 120), phone (opt,
digits), address1 (req, "start typing to search"), address2 (50), city (req), state (req), zip (req, 5). Help: "The
ZIP decides the plans offered in that state and the area code of new numbers; it is also the Wi-Fi Calling (e911)
address." USPS not found → `address_as_entered` "Use the address as entered (USPS does not know it: Wi-Fi Calling may
not turn on)". Per line: carrier (TMB / BLUECONNECTSATT), imei (14–16, "15 digits (dial *#06#)", required for AT&T and
eSIM), esim toggle (Physical default / eSIM), sim (required unless eSIM; TMO 19, ATT 20), type new / port, plan (cards
"You pay $X · Profit $Y", "Most chosen"), wfc ON (default) / OFF (T-Mobile). Port: number (10, Validate button),
carrier (OSP list), account, password; "Name and address on the old account are the same as the customer's" (ticked;
untick → name, address, city, state, ZIP). Server refusals: same SIM / port number twice, plan not offered in the state,
outside T-Mobile footprint, ZIP / postal city mismatch, ZIP refused before. Totals "N lines · Retail $ · Your cost $ ·
Your profit $", "Balance $X → $Y". Live checks auto or Check button (settings validate_imei / sim / port); SIM first
fills the network; IMEI without eSIM support forces Physical. Buttons Activate ("Activating… (up to a minute per
order)"), Save order, Cancel order; on phones a stepper (Customer, Line N, Review).

### Order model
Tables `activation_orders` (agent_id, paying_agent_id, status, customer JSON, line_count, total_price, charged,
parent_enrollment_id, telgoo_customer_id, add_to, message), `activation_order_lines` (order_id, line_no, carrier, plan_id,
telgoo_plan_id, plan_name, plan_amount, dealer_price, is_esim, sim, imei, is_port, port_number, port_carrier,
**lock_key UNIQUE** (SIM or port:number), status, enrollment_id, mdn, iccid, esim_code, transaction_id, wallet_status,
wfc_status, message), `activation_drafts` (encrypted data), `line_watch`, `portin_holds`, `port_details` (encrypted, 60
days), bulk tables, `transactions` (every call, secrets masked), dealer ledger.

Line statuses: pending → active | waiting | port_pending | failed | checking | finishing | cancelled. pending→failed:
pre-checks / gate timeout / refusal (lock cleared). pending→waiting: created and topped up without MDN, or account not
Dispatched (line watch). pending→checking: create unanswered, SIM stays locked, rechecked every minute for
`activation_noanswer_minutes` (15). failed→finishing→active / waiting: Check enrollment / Reconcile (claimed first, never
charged twice). waiting→cancelled: give up. port_pending→active / cancelled. Order: processing while any line pending /
finishing / checking, else done / waiting / partial / failed; "N of M line(s) activated, K waiting for the carrier."
wallet_status funded / failed / after_port / after_dispatch / already_active; wfc_status on / failed / off / off_failed /
n/a. Transaction IDs `ECO<order><step><6 digits>`.

### Step sequence (OrderService::submit)
1. Add a line: account looked up again on the server. 2. readForm (validation, catalog plan → carrier plan for the
state, footprint, ZIP-city). 3. USPS (setting). 4. Per-dealer order lock (15 s). 5. Guard: service switches, burst
limits (5/min, 60/h), plan in catalog (dealer cost), plan New / Port switches, daily limit, employee limit, balance ≥
total (MVNO exempt); refusals counted and emailed. 6. Insert order + lines in one transaction (unique lock_key: "A SIM or
number in this order is already being activated, or was activated before."). 7. Global gate: one order at a time from
first check until create answers (75 s; timeout: "Many activations are being sent right now. Nothing was activated or
charged"). 8. Pre-checks per line: SIM free and right carrier, IMEI (blacklist, eSIM), port validate; any failure deletes
the order: "Nothing was activated or charged. Please fix the highlighted lines." 9. Enrollment IDs. 10. Create (one call,
90 s + 15 s per line); no answer → checking (or failed + Check enrollment); port without answer → NEEDS_REVIEW. 11. Per
line: failure → not charged, lock freed; success → sale recorded, dealer debited (or held for a port), line active /
port_pending, port details encrypted. 12. After create, outside the gate: new line → account Dispatched / Active (5
reads, 2 s) then wallet top-up (plan amount; not retried after no answer), else after_dispatch (line watch); port → status
query; Wi-Fi Calling OFF then ON ("DUPLICATE PRODUCTS" = on); MDN lookup 3 × 2 s, else waiting + line watch. 13. charged =
active lines. 14. Results table (#, Network, Plan, Retail, Status, Number, SIM/eSIM, Wi-Fi Calling, Wallet, Trans #,
Message), polling every 15 s; eSIM QR pop-up (QR, ICCID barcode, MDN, activation code, iPhone / Android steps, Print).
Give up (line watch, 72 h): debit the customer wallet (by MDN), Inactive, refund the dealer, sale failure, line cancelled.

### Order queue and jobs
Order queue: Order (#id / Q-id), Enrollment, SIM, Status, Customer, Lines, Retail, By, Date, Actions; chips All, Saved,
Completed, Partly done, Failed, Processing, Waiting for carrier, Cancelled; search "order, SIM, enrollment, customer";
range 7 / 30 / 90 / 365 days; refresh, auto refresh 30 s. Saved: Resume, Cancel ("Nothing is activated or charged").
Submitted: View; failed line with enrollment: Check enrollment; MVNO: Reconcile, Release SIM hold.
Jobs: `activation:watch-lines` every minute (unanswered rechecks; line watch sweep every 10 min; 20 due; 3 × 15 s loops
for new lines' first 15 min), `bulk-activation:work` every minute (55 s), port-in resolution every minute (45 queries,
hourly auto-cancel), nightly eSIM MDN sync. Line watch intervals: 1 min under 15 min, 5 min to 6 h, then hourly; stops
at 14 days; eSIM without ICCID → assign eSIM (hourly, 3 times); Dispatched and wallet short → one top-up (retry 5 min × 3);
alert at 60 min; give up at 72 h; dashboard "Needs your attention".

### Port-in, bulk, Add a line, wording, settings
Port: validated before create; price held ("Port submitted. $X is on hold until the number moves (returned if the port
is cancelled)."); classify complete (charge, email, wait Dispatched, fund wallet; 6 h → review) / resolution (email once
per code) / closed (hold returned, line cancelled, email); 24 h of errors → closed; auto-cancel 30 days. Port queue:
Number, Status, Customer, Carrier, Dealer, Amount, Submitted; states progress, resolution, review ("EcoMobile is checking
it with the carrier"), completed ("Number moved, the plan starts shortly"), cancelled; actions Check status, Update details
(only flagged fields), Details (reveal logged), Cancel, MVNO settle. Resolution text e.g. "The account PIN / passcode does
not match. (8A-…)"; T-Mobile codes 8A account / PIN, 6A / 6P name / address. Signed fix link (account last 4, PIN dots).
Bulk: dealer, carrier, SIM type, plan, Wi-Fi Calling; customer Same (form) / Different (file); lines pasted or file,
eSIM quantity; max 5,000, batches of 100; check without carrier calls (30-min token, money coverage); worker one line =
one submit as the dealer; waiting_funds; sending > 15 min → unknown, never resent; run queued / running / waiting_funds /
stopped / done; line pending / sending / active / waiting / failed / unknown; stop, continue, retry failed, delete, CSV,
eSIM QR sheet. Add a line: own enrollment with the parent; account address kept; each line topped up itself (only
renewals to the parent). Wording: never "Telgoo5" / "VCare"; "Nothing was activated or charged", "Not charged", "Ported.
$X charged.", "Waiting for the carrier: the line is accepted but has no phone number yet. The portal keeps checking and
completes it when the number arrives."; no activation receipt email (on-screen results and QR). Settings: carrier
profiles (TMB imei optional, Wi-Fi Calling, SIM 19; ATT imei required, SIM 20), rate limits 5 / 60 / alert 5, validate_*
manual, tmo_footprint_check block, activation_usps no, add_line_scope any, activation_noanswer_minutes 15, line_watch
alert 60 / auto yes / give up 72 h, port_auto_cancel_days 30, service switches, daily limits, maintenance pause.
