# Decisions: EcoMobile BSS/OSS

Decisions for the EcoMobile BSS/OSS (copied from the dealer portal planning session, Dec 3 2026).
Staff-only: aggregator and Telgoo5 names never appear in anything a dealer or customer sees (see CLAUDE.md).
Background and the aggregators' APIs: `docs/carriers-and-bss.md` in the dealer portal repository. Questions for 321: `docs/321-checklist.md`.

## The picture (owner, Dec 3 2026)

PWG, BlueConnects and 321 are **MVNAs (aggregators)**. PWG and BlueConnects run their business on Telgoo5 themselves;
321 has its own BSS/OSS.

```
Today:   Portal / My Account / self-activation ─► Telgoo5 ECO ─► Telgoo5 PWG (MVNA)          ─► T-Mobile
                                                              └► Telgoo5 BlueConnects (MVNA) ─► AT&T
New:     Portal / My Account / self-activation ─► EcoMobile BSS ─► 321 BSS (MVNA)            ─► T-Mobile
Later?:                                           EcoMobile BSS ─► PWG / BlueConnects directly
```

| Aggregator | Network | Reached through |
|---|---|---|
| PWG | T-Mobile | Telgoo5 ECO (today) |
| BlueConnects | AT&T | Telgoo5 ECO (today) |
| 321 Communications | T-Mobile | EcoMobile BSS (new) |

The EcoMobile BSS takes the role Telgoo5 ECO has today: the MVNO's retail side (customers, lines, customer wallets,
plan periods and renewals, SIM inventory, reconciliation against the aggregators). The aggregator does provisioning,
porting and the wholesale line.

## Decisions

| # | Decision | Date |
|---|---|---|
| 1 | The BSS is a **separate application with its own database**. The portal connects to it the way it connects to Telgoo5 today (an API). | Dec 3 2026 |
| 2 | Telgoo5 ECO keeps the existing lines. Moving them is a later discussion. | Dec 3 2026 |
| 3 | The BSS is built so PWG and BlueConnects can be connected **directly** later (one supplier interface, one adapter per aggregator). | Dec 3 2026 |
| 4 | Dealers and customers see only the **network** (T-Mobile, AT&T), never the aggregator. | Dec 3 2026 |
| 5 | **Physical SIM: the SIM decides** the aggregator. SIM validation looks the ICCID up in inventory (loaded from each aggregator's SIM files); 321 SIMs are separate stock. There is no choice. | Dec 3 2026 |
| 6 | **eSIM: the plan decides.** Each catalog plan has an "eSIM goes to" aggregator per network, set by staff (Plan Editor). Example: eSIM + $10 Plan → 321. AT&T eSIM → BlueConnects for now, changeable the same way. | Dec 3 2026 |
| 7 | One catalog plan can be carried by several aggregators, with one plan code per aggregator (e.g. $10 Plan on 321 and on PWG). | Dec 3 2026 |
| 8 | Plan list: a physical SIM shows only the plans its aggregator carries; eSIM shows all the network's eSIM plans. | Dec 3 2026 |
| 9 | Order screen: eSIM = plan first, then the aggregator is known; physical SIM = SIM first (as today). eSIM port-in follows the plan too. | Dec 3 2026 |
| 10 | Plan changes and renewals stay on the line's aggregator. Moving a line to another aggregator is a SIM change (later feature). | Dec 3 2026 |
| 11 | **eSIM stock** is a list loaded per aggregator (as with PWG and BlueConnects in Telgoo5 today). At activation the BSS takes the next free eSIM, sends it to the aggregator, marks it used. | Dec 3 2026 |
| 12 | The next free eSIM is **reserved in one locked step**, so two activations never get the same one. Failure → back to stock; refused by the aggregator → marked "check", never handed out again. | Dec 3 2026 |
| 13 | **Money stays in the portal**: dealer wallet, catalog dealer cost and commissions work the same for 321 lines as for today's carriers. | Dec 3 2026 |

## Decided Dec 3 2026 (second round)

| # | Decision |
|---|---|
| 14 | **Laravel / PHP 8.3** (same as the portal), MySQL-compatible database, Redis queues, the Laravel scheduler. The load is set by the aggregators' rate limits (about 8 transactions/second), not by the language; the API boundary lets a busy part be rewritten later if ever needed. |
| 15 | **Hosted in a public cloud that can scale (AWS or Google Cloud)**, not the cPanel account: queue workers and the scheduler run all the time, and outbound calls leave from a **fixed IP address** the aggregators can allow-list. Which cloud: to decide. |
| 16 | **Its own private repository** (e.g. `garvingarmo/ecomobile-bss`) with its own CLAUDE.md. Table changes are Laravel migrations, shown as a dry run first. |
| 17 | **SIM inventory lives in the BSS**: import of every aggregator's SIM and eSIM files, routing by ICCID, the eSIM pool. Dealer assignment comes later (below). |
| 18 | The portal's old `sim_inventory` / `sim_assignment` code is **rebuilt, not patched**. |

## Decided Dec 3 2026 (third round)

| # | Decision |
|---|---|
| 19 | **Google Cloud** (EcoMobile's DNS is already there). Layout: Cloud Run (API and staff site, scales; a separate always-on worker service), Cloud Scheduler, Cloud SQL (MySQL), Memorystore (Redis), Cloud NAT with a reserved static IP for every aggregator call, Secret Manager, deploys from GitHub Actions (production waits for the owner's approval). |
| 20 | **The BSS is built on Google Cloud from the start.** The portal, My Account and self-activation stay on the GoDaddy server and move to Google Cloud later, as a separate project. |
| 21 | **Staff screens**: the BSS has its own staff site (customers, lines, inventory, aggregator logs, reconciliation); the portal's MVNO / CSR pages also show BSS information for convenience. |
| 22 | **Repository `garvingarmo/ecomobile-bss`** (private). The owner creates it on GitHub (Claude's access cannot create repositories); its CLAUDE.md and first docs are drafted in this session. |

## Decided Dec 3 2026 (fourth round): PWG first, on the current VPS

| # | Decision |
|---|---|
| 23 | **Replaces 20.** The BSS is built and run **on the current GoDaddy VPS** (cPanel) for now, and moves to Google Cloud later. Reason: PWG already accepts calls from this server's IP, the PWG credentials, plans and SIMs are in hand; 321 is not ready yet. |
| 24 | **PWG is the first aggregator connected directly** from the BSS (XML API, same login the portal's Validate SIM uses). 321 follows when its account and answers arrive. The supplier interface stays the same. |
| 25 | **PHP 8.5** on the server (ea-php85, 8.5.13, the same as the portal). Redis installed on the VPS, listening on 127.0.0.1 only, with a password kept on the server; the BSS uses the Predis library (no PHP extension). |
| 26 | **Staff accounts need only a valid email** (owner, Dec 4 2026): any domain, in-house or outsourced; sign-in is password + two-factor. No Microsoft sign-in (SSO) planned. |
| 27 | **Activations while a carrier is paused or down are refused for now** (owner, Dec 4 2026): activate and port-in are refused at once with a reason, nothing is stored. Back-office setting Settings → Carriers (Refuse / Queue). Other requests (suspend, restore, changes) still wait in the queue. |
| 28 | **The PWG login may use every API call PWG provides** (owner, Dec 4 2026), as long as calls come from the registered server IP. Activate, plan purchase, hotline, disconnect and the rest can be built and switched on per function. |
| 29 | **Staff accounts unused for 60 days are switched off automatically** (owner, Dec 4 2026): checked daily; an account never used counts from its creation; the last active admin is never switched off. Days in Settings → Security (0 = off). |
| 30 | **PWG wholesale cost is per line, through its billing code** (owner, Dec 4 2026; PWG letter effective Nov 12 2023). "Billing rate plan" is replaced on each PWG plan by **Billing code**: the code its new lines are activated on (`BillingCode` on Activate, Reconnect, Port-in). Each billing code has its own rules and monthly rate (history kept): Carriers → PWG → Billing codes. A code used by a plan can't be retired. `ChangeBillingCode` moves a line later: by Thursday night Eastern time, once a week per line (PWG invoices weekly per day, monthly true-up of overages). Plan 511 activates on `G01POOL500` (as today). |
| 31 | **Wholesale optimization per carrier** (owner, Dec 4 2026): the BSS reviews every line weekly and moves a line's billing code when its usage makes another code cheaper. Design and open questions: docs/carrier-structure.md, "Wholesale optimization". Not built yet. |
| 32 | **A line on `M04SUSPEND` must go back to its home code before it has usage again** (owner, Dec 4 2026: failure means catastrophic losses). The BSS keeps each line's home code and code history; on a top-up it sends `ChangeBillingCode` back to the home code and confirms it **before** buying the plan and removing the hotline; a refusal raises an urgent alert and retries; a daily check alerts on any M04SUSPEND line that is not suspended or shows usage in the CDRs. No line is moved to M04SUSPEND by the BSS until top-ups go through the BSS. To confirm with PWG: a same-week move back is allowed; changes take effect immediately. If not, suspended lines stay in their pool. |
| 33 | **Non-payment suspension is a plan change in PWG** (owner, Dec 4 2026). When a plan expires unpaid and PWG puts the line out of credit, the BSS changes the line's PWG plan, behind the scenes, to **888 "SUSPEND Plan"** ($0, services hotlined). In the BSS the customer stays on their plan (e.g. $20) as the plan payment is expected for, status suspended. On a top-up for that plan, the BSS immediately changes the PWG plan back to the plan's PWG plan and removes the hotline; on a plan change with payment (up or down), straight to the new plan's PWG plan. Billing code while suspended: 888's. On return **on the same plan**, the line gets back **the code it had before the suspension** (its home code, even one set by the optimization), not the plan's default (owner, Dec 4 2026); on return on a different plan, and on **any plan change**, the new plan's default code: a customer moving up is expected to use more, moving down less, so their old code no longer fits (owner, Dec 4 2026); the weekly review can then move the line again. Decision 32 applies: code confirmed back before the hotline is lifted. Dealers and customers never see plan 888. |
| 34 | **The BSS updates itself after the tests pass on main** (owner, Dec 4 2026: "push updates yourself, like the dealer portal"). A key on GitHub can run only `bss-pull.sh` on the server (fast-forward). Updates with a migration or new packages are refused by the script and stay with the owner (dry run first). docs/DEPLOY.md. |
| 35 | **Lifecycle of a prepaid line that is not renewed** (owner, Dec 4 2026): plan expires → grace period (line **suspended**, always for prepaid; PWG plan 888) → deactivated → reactivation window (same number, reactivation fee) → number released. Settings are **defaults for all plans; any plan can set its own** grace days, reactivate within and reactivation fee (owner, Dec 4 2026); renewal reminders belong to the notification settings, not here; the plan page shows its timeline and marks its own values. The old "line during / after grace" and "deactivate after suspended" settings are gone. |
| 36 | **Prepaid and postpaid have separate defaults** (owner, Dec 4 2026): prices shown (tax added or included) and the lifecycle. Postpaid: bill due → grace (line keeps working) → suspended N days → deactivated → reactivate within → released. A plan uses the defaults of its service type and can set its own. Settings → Plans and lifecycle has one section per type, the timeline above its settings. |
| 37 | **Lines in the BSS and the suspension flow** (owner, Dec 4 2026). The BSS keeps its own lines (staff page Lines; test lines activated straight in the BSS first). The 888 flow runs **only on BSS lines**: today's PWG lines stay in Telgoo5, whose renewals would not move a line back from 888. Expired unpaid prepaid line (checked every 15 minutes) → PWG `ChangePlan` to the carrier's suspend plan (Carriers → PWG → Settings: Suspend plan 888), customer keeps their plan. Top-up → billing code first and confirmed (home code on the same plan, the new plan's code otherwise), then `ChangePlan` back, then `RemoveHotline`; any failed step stops with the reason on the line, a refused code is urgent and the line stays suspended. Moving the code to M04SUSPEND while suspended and an extra `Hotline` are off until PWG confirms (same-week move back; whether 888 hotlines by itself). Daily check flags a line on the suspend code that is not suspended. Activations, top-ups and suspends: admin; CSR can view. |
| 38 | **Customer accounts** (owner, Dec 4 2026). Every BSS line belongs to a customer account: account number `EM` + 7 digits (EM1000001), account holder's name, contact phone, email, service address, account PIN (encrypted; staff see it only on request, every look logged with the reason). Settings → Activation decides, at any time, what is asked: phone, email and service address each Required / Optional / Not asked (defaults: optional, optional, required); PIN chosen by the customer or generated (default generated), its length; whether the holder's name and address go to the carrier with the activation (default on: PWG Activate takes firstName, lastName, address1, address2, city, state). Activate a line starts from the customer (find, or New customer: the customer and the first line in one form). **An account exists only once its first line is activated** (owner, Dec 4 2026): held as pending while the carrier answers; refused or stopped before the carrier: nothing kept; no answer: kept pending with the line to check; the account number is given on activation. Not yet: customer wallet (money stays in the portal, decision 13), E911 address per line, family / pooled accounts, My Account sign-in, the portal API. |
| 39 | **SIM check and IMEI before activation** (owner, Dec 4 2026, as the dealer portal). Before Activate is sent: a SIM in BSS inventory must belong to the chosen carrier and be free (Settings → Activation can require every SIM to be in inventory; off until the carrier's SIM files are imported); then the carrier must say it can be activated (PWG QuerySIM: activation eligible). A refusal or no answer stops it, nothing stored or sent. Phone IMEI on each line: Settings → Activation (required / optional / not asked; default optional, 14 to 16 digits), sent to PWG with Activate (`imei`). |
| 40 | **New lines wait on PWG plan 999 until paid** (owner, Dec 4 2026). PWG plan 999 "STARTER PLAN" is the activation plan (Carriers → PWG → Settings: Activation plan 999): a new line is activated on it, restricted and hotlined, with the billing code of the plan the customer bought (so starting the plan is a plan change only). The top-up moves it to its plan (ChangePlan, the plan period starts) and removes the hotline (RemoveHotline lifts Restricted, confirmed on the first test line): the same steps as a return from 888. Activation tops up the line itself ("Top-up paid" on the form, on by default); unpaid, the line shows Pending payment and is never suspended by the expiry check. 999's own billing code: M04SUSPEND (rate plan .35 MRC, as 888). Its throttle is 64 Kbps (PWG's page shows 64Mbps in error). |
| 41 | **A customer's suspension is a hotline only** (owner, Dec 4 2026). Suspend from the line page = the customer asked (lost or stolen phone, customer request): PWG Hotline only; the BSS plan, the carrier plan, balances, renewals and payments carry on (status "hotlined"; top-ups renew as usual); Remove hotline lifts it. Plan 888 is only for non-payment (no revenue), done by the expiry check; plan 999 only for new lines waiting for their first payment. A line suspended by request whose plan then expires unpaid moves to 888 like any other; its return removes the hotline, so staff hotline it again if the phone is still lost. The line page keeps a folded "Non-payment suspension (for testing)". |
| 42 | **E911 address and Wi-Fi Calling on PWG, and the request formats from PWG's API document** (owner, Dec 4 2026). The account's service address is the E911 address (as the dealer portal). It goes with Activate, Purchase and ChangePlan in PWG's `E911ADDRESS` block (STREET1, STREET2, CITY, STATE, ZIP); PWG then adds Wi-Fi Calling when the plan has it. When PWG answers "Failed To Add WFC...", the BSS sends AddWFC (mdn, esn, `e911Address`); without a complete service address the line notes it. The line page has Add Wi-Fi Calling. Checked against PWG's API document (10/23/2023): Activate takes esn, planId, zip, BillingCode, E911ADDRESS (no name, address or IMEI fields: those were ignored); ChangeBillingCode takes `billingcode`; Hotline's `hotlineChargeable` is 0 (free). The Telgoo5 rule "Wi-Fi Calling OFF then ON" is for Telgoo5; on PWG the E911 address goes with the plan, or AddWFC / UpdateE911Address. Line page Wi-Fi Calling (owner, Dec 4 2026): Add (AddWFC), Update E911 address (UpdateE911Address; each line keeps its own E911 address, starting as the service address), Remove (PWG's document has no request: ask PWG; the button says so), Check at the carrier (GetServiceInfo features). |
| 43 | **AT&T APEX: the BSS runs the prepaid clock** (owner, Dec 5 2026). APEX (AT&T Partner Exchange) is AT&T's business postpaid API, a separate carrier alongside BlueConnects (dealers and customers see only "AT&T"). It has no prepaid concept (no top-up, purchase, expiry, balance or usage): a line keeps its rate plan until changed and AT&T bills the billing account monthly. For APEX lines the BSS keeps the plan period, grace, suspension and deactivation itself, and AT&T only receives rate plan and status changes. Study: docs/apex-api.md; questions for AT&T: docs/apex-checklist.md. |

## Decided Dec 14 2026: activation waits for payment (BSS lines)

- Every line the BSS activates (staff New activation, Activate a line, port-ins) waits, held at the carrier, until
  it is paid: status **Pending payment**, hotlined, no expiry. PWG: activated on **999 STARTER PLAN** (Carriers → PWG →
  Settings → Activation plan = 999), hotlined. Without an activation plan the line is activated on its own plan and still
  waits (PWG holds new lines in Pending Activation).
- The payment starts it (`LineService::topUpFromWallet` → `restore`): plan change from 999 to the plan, then the hotline
  off (always, for a new line); the plan period (30 days) runs from then. Refused at the carrier: the money goes back to
  the wallet and the line keeps waiting.
- A top-up on a pending line only starts it (no plan is bought); suspension is refused; the expiry check skips it.
- Staff say how a payment was taken (cash, card at the store, other) or choose "Not paid yet".
- Unpaid lines are not cancelled automatically: staff decide (Lines → status Pending payment).
- Dealer portal orders are not part of this change.
- PWG AdjustBalance (owner's tests, Dec 14 2026): balances work on the running subscription (read from GetServiceInfo
  first); the expiry date must be **MM/DD/YYYY** (2027-01-20 refused with "MM/DD/YYYY FORMAT EXPECTED", 01/20/2027
  taken). After an expiry change the BSS reads PWG's date back and its paid-through date follows only when it matches.
- `lines:mark-pending {number}` (dry run, then `--apply`) sets back a line that was marked active although its plan
  never started and nothing was paid ((619) 248-0559, Dec 4 2026).

## Hosting facts

- Dealer portal (production and likeprod): GoDaddy VPS in **Phoenix, Arizona** (checked Dec 3 2026).
- EcoMobile's DNS is on Google Cloud DNS.
- Region for the BSS: proposed near 321's servers (most calls in an activation go BSS → 321); the portal follows to the
  same region when it moves. To decide once 321 says where they are.

## Phase 1 scope (proposed, not yet agreed)

SIM / eSIM inventory and routing · physical SIM and eSIM activation on 321 · port-in · customer wallet, top-up and
monthly renewal · suspend on expiry, restore on payment, deactivate after the grace period · Wi-Fi Calling with E911 ·
usage and balance · staff site · reconciliation against 321's invoice. Later: AutoPay, My Account and self-activation on
the BSS, moving a line between aggregators, PWG / BlueConnects direct.

What depends on 321's answers (`docs/321-checklist.md`): who keeps the plan period (if 321 does not, the BSS runs
the whole clock: renew → suspend → deactivate), polling vs notifications, how eSIM activation codes are delivered.

## Future enhancement: SIM assignment (owner, Dec 3 2026)

Not in phase 1. Today SIMs are not assigned to dealers.
- Assign SIMs to master agents / dealers (by range, file or scan), passed down the chain; every move logged.
- Track where each SIM ends up.
- Lock a SIM to a dealer's accounts so only they can activate it.
- **SIM-based incentive**: the distributor / dealer the SIM was assigned to may earn an incentive wherever the SIM is
  finally activated.
- The portal has an old, unused start: table `sim_inventory` (columns `residual_master_id`, `residual_sub_id`,
  `residual_emp_id`), `sim_assignment`, page `admin/my-sim-inventory` (`Admin\SimController::simRenge`). Raw SQL and
  ranges only: rebuild, do not patch.

## Waiting for

- The SIM file layout from each aggregator (headings + 2–3 rows, no PUK / PIN / Ki / OPc): owner, later.
- 321's answers to the checklist: the owner has only the API document so far.
- The owner creates `garvingarmo/ecomobile-bss` and gives Claude's GitHub app access to it.
- 321's server location → the Google Cloud region.

## Done

- Dec 3 2026: picture, routing rules (SIM decides / plan decides), eSIM pool, money in the portal; 321 checklist started;
  Laravel, cloud hosting, own repository, inventory in the BSS;
  Google Cloud, BSS on Google Cloud first and the portal later, staff screens.
