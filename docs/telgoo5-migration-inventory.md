# Telgoo5 migration inventory: everything to replace before Telgoo5 is switched off

Owner, Dec 8 2026: "remove Telgoo5 as a BSS, move all customers to our BSS, and integrate the dealer portal to our BSS".
Telgoo5's API is not used by the BSS (owner, Dec 8 2026). Staff-only document (Telgoo5 is confidential).

Sources: the dealer portal's code (`garvingarmo/dealerportal`, branch `release/3.20`, Dec 8 2026), its Telgoo5 REST
reference (`docs/telgoo5-api-reference.md` there) and `docs/telgoo5-study.md` here. "Portal files" are paths in the
dealer portal repository.

**Status:** ✅ built in the BSS · 🟡 partly built · ⬜ to build · ⏳ waiting on a carrier or the owner · ➖ not needed
(dropped, or stays in the portal).

## 1. Telgoo5 REST calls the portal makes (`vcareapi.com:8080`)

| Telgoo5 call | What the portal uses it for | Portal files (main) | BSS replacement | Status |
|---|---|---|---|---|
| `authenticate` | Single-use token before every call | Services/Telgoo5/Client.php | BSS API: one signed key per system (channels), no tokens | ✅ |
| `check_service_availability` | ZIP → coverage + enrollment ID before an activation | Helpers/*Activation*, Activation/OrderService.php | Coverage check per carrier (PWG GetCoverage, Telispire VerizonCoverage_Check) + service area (ZIPs) | 🟡 service area ✅; carrier coverage call ⬜ |
| `plan_list` | Telgoo5 plans per ZIP; plan sync | Services/Telgoo5/PlanSync.php, ops/telgoo5-plans-sync.php | BSS plans, carrier plans, billing codes, prices per state; catalogs via BSS API (PlanApi) | ✅ (dealer catalogs: see 5) |
| `payment_details` | Price, discounts, **taxes (SureTax)**, fees before paying | activation views (planlist, gsm*Process) | BSS price + tax rules (TaxRule) + fees | 🟡 tax rules ✅; quote endpoint for the portal ⬜ |
| `make_payment` | Customer pays (card / Stripe hosted) on the top-up site | Frontend/TopUpController.php | BSS payments + wallet (portal keeps its Stripe / Fortis processors and posts the payment to the BSS) | ⬜ |
| `create_prepaid_postpaid_customer_v2` | Create customer + line (new number or port-in), single or multi-line | Helpers/*Activation*, Activation/OrderService.php | BSS customers + activate line (CustomerController store / activate, LineService::activate) | ✅ new number on PWG; ⬜ via the BSS API; ⬜ port-in; ⬜ multi-line in one order |
| `validate_portin`, `query_portin`, `update_portin` (`/port`) | Port-in check, status, fix | Activation/OrderService.php, PortinActions.php, Cron/PortinResolutionController.php, PortFixController.php | PWG ValidatePort, ActivatePortin, QueryPortInStatus, ModifyPortIn, CancelPortIn; Port-ins page, line page fix / cancel | 🟡 staff ✅; BSS API for the portal ⬜ |
| `customer_info` | Line / account lookup: plan, expiry, wallet, status, family, eSIM QR, disconnection info (32 places) | CustomerLookup.php, LineWatch.php, LineStatusRunner.php, TopupFamily.php, WifiCalling.php, OrderService.php, many ops/ | BSS customer + line records (the BSS is the source of truth) + BSS API line lookup | 🟡 records ✅; API lookup ⬜; eSIM QR ⬜ |
| `line_inquiry` | Carrier's live status and balances (KB) | CustomerLookup.php, LineStatusRunner.php, WifiCalling.php | PWG GetServiceInfo (line details) | ✅ (lookups live) |
| `get_usage` | Usage for the customer lookup | CustomerLookup.php, LineStatusRunner.php | PWG GetServiceInfoOnlyOcs / QueryUsage | ⬜ |
| `add_wallet` (REST) | Money into the **line's** wallet (activations, Add a Line, top-ups) | APIHelper.php, Gsm*Helper.php, PortinHelper.php, OrderService.php, LineWatch.php | BSS line wallet / payment record → renew or change plan (LineService::topUp) | 🟡 top-up → plan ✅; wallet ledger ⬜ |
| `change_plan` | Reconnect & renew of a lapsed line | LapsedRenewal.php | LineService::topUp / changePlan; reconnect ⬜ | 🟡 |
| `change_account_status` | Inactive when giving up on a line; Active for Reconnect & renew | LapsedRenewal.php, LineWatch.php | Line status in the BSS + PWG Disconnect / Reconnect / Hotline | 🟡 suspend / restore / hotline ✅; disconnect / reconnect ⬜ |
| `change_feature` (WFC) | Wi-Fi Calling on (OFF then ON) / off with the E911 address | WifiCalling.php, *Helper.php | PWG AddWFC, UpdateE911Address; remove: request unknown | 🟡 add / update ✅; remove ⏳ PWG |
| `assign_esim` | eSIM on activation / later | OrderService.php, LineWatch.php | PWG GetESIMProfile (QR / activation code) | ⬜ |
| `get_inventory_sim_detail`, `check_esn_status` | SIM and device checks before activation | Gsm*Helper.php, APIHelper.php, OrderService.php | BSS SIM inventory + PWG QuerySIM (✅), PWG QueryDevice (IMEI) | 🟡 SIM ✅; device ⬜ |
| `check_device_compatibility` | Device check page | DeviceCheck.php, GsmPlus controllers | PWG QueryDevice, Telispire Verizon_ValidateDevice | ⬜ |
| `update_information`, `change_address` | Customer name / address changes | LineChanges.php, PrefundPins.php | BSS customer edit (+ USPS form) | ✅ (via the BSS API ⬜) |
| `sim_swap` | Change SIM | LineChanges.php | PWG SwapESN | ⬜ |
| `mdn_change` | Change number | LineChanges.php | PWG SwapMDN | ⬜ |
| `vm_reset` | Voicemail reset | LineChanges.php | PWG ResetVoicemailPassword | ⬜ |
| `add_card`, `saved_card_list`, `update_card`, `remove_card`, `set_autopay`, `check_autopay`, `cancel_autopay` | Customer cards and autopay | LineChanges.php, ops/autopay-cards-check.php | BSS autopay: card tokens at the processor (Stripe / Fortis), never card numbers in the BSS; renewal charges the token | ⬜ (decision needed: processor) |
| `validate_pin` (REST), `redeem_pin` | Top-up PINs (prefunded PINs) | TopUpPinController.php, PrefundPins.php, ops/pin-check.php | BSS PINs (generate, sell, redeem → wallet), or drop PINs | ⬜ (decision needed) |
| `/dealer` (dealer wallet) | Telgoo5's dealer wallet | (1 reference) | Dealer money stays in the portal (dealer credit, commissions) | ➖ portal |

## 2. Telgoo5 XML calls (`vcareapi.com/vcareOssApi/…`, through `telgooSubmit`)

| XML request | Use | Portal files | BSS replacement | Status |
|---|---|---|---|---|
| `AddWallet` (credit, and `DEBITCREDIT` DR = debit by MDN) | Top-ups, Bulk Top Up, refunds, giving up on a line (debit), PIN top-ups | BulkTopUpJob.php, LineWatch.php, RefundTopupController.php, TopUpPinController.php, CronJobController.php, SimActivationHelper.php | BSS wallet ledger (credit / debit / refund, by line) | ⬜ |
| `ValidatePin`, `RedeemPin` | PIN checks and top-ups | Classes/API.php, ValidationPinController.php, PrefundPins.php | As PINs above | ⬜ |
| `Payment`, `CreateCustomerPrepaid` | Older SIM activation flow | SimActivationHelper.php | BSS activation | ➖ (old flow; retire) |
| `GetCustomerInfo`, `QueryPortin`, `UpdatePortin` | Older GSM pages, port-in cron | GSMController.php, CronJobController.php, JoshController.php | As REST port-in / lookup | ⬜ (with port-in) |
| `ValidateByod` | BYOD device check | AgentController.php | Device check | ⬜ |
| `GetInventoryInfo` | SIM inventory | config `telgoo5_inventory` | BSS SIM inventory | ✅ |

Other XML in `Classes/API.php` (`createcustomer`, `addwallet`, `Topup`, `customerquery`, `resendphone`, `resetpassword`,
`addminutespin`, `addwalletpin`, `upgradephone`, `getpuk`, `addnote`, `validateportin`, `portinsubscription_tmb` on
`subapi/echoAPI`) is defined but only reached from inside that old file: to confirm unused, then retire.

## 3. What Telgoo5 does by itself (no call from the portal): the largest part

| Telgoo5 behaviour | BSS replacement | Status |
|---|---|---|
| **Renewal at expiry** from the line's wallet (the prepaid clock) | BSS prepaid clock: paid_through, renew on top-up, `lines:suspend-expired` (non-payment → plan 888, hotline), restore on top-up | ✅ for BSS lines |
| Autopay: charges the saved card before expiry | BSS autopay job (processor token) | ⬜ |
| Grace period → suspend → disconnect (and the disconnection reason) | BSS lifecycle settings + suspend ✅; disconnect after N days ⬜ | 🟡 |
| Customer **SMS / email notices** (renewal reminders, low balance, payment receipts, expired, port-in status) | BSS notices (templates, sender, opt-out); list of what Telgoo5 sends today needed | ⬜ ⏳ owner: list |
| **Taxes and fees** (SureTax by service ZIP) | BSS tax rules (per state / ZIP) | 🟡 rules ✅; to match SureTax totals ⬜ |
| Family / shared accounts (renewals to the parent) | BSS: one customer, several lines; "renewals go to the family parent" rule | ⬜ |
| Customer self-care (My Account login, change plan, pay) | BSS API for My Account (channel `myaccount`) | ⬜ |
| eSIM QR stored per line | Line eSIM details from PWG GetESIMProfile | ⬜ |
| Port-in tracking and resolution | BSS port-in queue (status polling, fixes, cancel) | ⬜ |
| Usage / CDRs, invoices | PWG usage and MDN snapshot (`docs/pwg-cdr.md`); BSS receipts | ⬜ |
| Reports (sales, activations, renewals) | Portal reports stay (dealer side); BSS reports for lines and money | ⬜ |
| AT&T lines through **BlueConnects** (Telgoo5 is the only connection) | BlueConnects direct API, or move the customers to AT&T APEX | ⏳ owner / BlueConnects |
| Customer records, PINs, port-out PINs | BSS customers (PIN encrypted ✅); port-out PIN ⬜ | 🟡 |

## 3b. Confirmed by the dealer portal session (Dec 8 2026, release 3.20 / production 3.19.14)

**Transports.** REST `vcareapi.com:8080/<path>` with `action` (one client, `Services/Telgoo5/Client.php`; adds agent_id,
token, source; logs every call). XML `vcareapi.com/vcareOssApi/<Endpoint>/` via `telgooSubmit()` (own credentials block
per request): kept only for wallet credit / debit, PINs and old pages.

**Authorization.** `/authenticate` → token; tokens are single-use (each reply gives the next, ~15 s), cached 10 s per
user under a lock, so calls are strictly one at a time (exception: bulk device checks, up to 5 in parallel with their own
tokens). One Telgoo5 agent for the whole portal; no dealer or customer login at Telgoo5.

**Activation call order (live, never parallel, no pauses):** get_inventory_sim_detail → get_query_device (TMO) /
check_device_compatibility (ATT) → validate_portin → check_service_availability → create_prepaid_postpaid_customer_v2
on REST `/customer` (all lines in one call, timeout 90 s + 15 s per line; no answer = unknown, checked with customer_info, never re-sent) → per line add_wallet (the line
itself; Telgoo5 activates the account) → eSIM: assign_esim, customer_info QR → T-Mobile: change_feature WFC OFF then ON
→ customer_info until the MDN appears (line watch, eSIM MDN sync). Port lines: top-up after the port completes.

**Payments.** Customer top-up (single, bulk): XML AddWallet CR (CASH, PIN, CREDITCARD), by MDN; single top-up goes to
the family parent, bulk has no family check. Debit: AddWallet DR by MDN (bulk debit, refunds, give-up). REST add_wallet
by enrollment (activations, line watch) also works on Inactive accounts; XML does not. Top-up only when Dispatched,
Active or Suspend. PIN top-up: XML ValidatePin, then AddWallet PIN; RedeemPin for prefunded kits. Reconnect & renew:
change_account_status Active (electronically, free period starts) then change_plan (WALLET, RENEW / CHANGE, IMMEDIATE).
Cards and autopay (/cards, /autopay): release 3.20 only, not live. Dealer wallet, cards, ACH, invoices: portal + Fortis,
no Telgoo5.

**Managing customers.** customer_info (~29 places), line_inquiry (trust it over line_status after a reconnect; data in
KB), get_usage, change_account_status (reconnect and give-up only), change_feature (WFC), vm_reset, update_information,
change_address, mdn_change (once per 30 days), change_plan, Line Status runner (customer_info + line_inquiry + get_usage).

**Other.** plan_list per ZIP (plan sync; 1,424 plans; no status / type); reports from the portal's own transactions; no
notes sent to Telgoo5. Crons calling Telgoo5: activation:watch-lines, bulk-topup:work, bulk-activation:work,
line-status:work, port-in resolution, eSIM MDN sync.

**Telgoo5 does by itself:** activates a Dispatched account once the wallet holds the plan amount; monthly renewal from
the wallet (family: parent's wallet), lapse / disconnect when short; port processing; MDN assignment (minutes later for
eSIM); autopay charges (when 3.20 cards go live). **The portal does not depend on Telgoo5 customer SMS / emails**: its
emails are its own (SendGrid). Whether Telgoo5 sends customers its own SMS / emails: to confirm in the Telgoo5 portal
review.

**Quirks:** single-use tokens; create timeout = unknown result; REST vs XML wallet on Inactive accounts; line_status vs
line_inquiry after reconnect; plan_list missing status / type and some codes in a few states; open questions with
Telgoo5: error 505, autopay card_id, multi-line wallet, leftover Inactive accounts.

**Corrections to section 1:** `check_esn_status` is the portal's log name for `get_inventory_sim_detail`; REST
`validate_pin` is ops-only (live PIN checks are XML ValidatePin); add `get_query_device` / `check_device_compatibility`
(device check), port update / cancel on `/port` (request_name `port`, enroll_id; the action names come from the portal's
config `services.portin.update_action` / `cancel_action`, not a fixed name), and `/cards`, `/autopay` (3.20 only). Legacy GSM pages (XML CreateCustomerPrepaid,
Payment, GetInventoryInfo, ValidateByod, QueryPortin / UpdatePortin) are superseded: dead for the BSS. SIM stock lives
in Telgoo5's inventory (uploaded by EcoMobile), not in the portal.

## 4. Not Telgoo5 (stay as they are, listed so nothing is forgotten)

- Portal → **PWG XML directly** (`Classes/API.php`: Activate, Purchase, ChangePlan_pwg, Hotline, SwapMDN, SwapESN,
  Disconnect, Reconnect, port-in, AdjustBalance …): replaced by the BSS's PWG connection once the portal calls the BSS.
- Portal → **Telispire** (`xml_submit` with `TALAPI`, CDMA pages): moves to the BSS's Telispire connection.
- Inteliquent (numbers), provision.iot1.com, Stripe, Fortis, Plaid, ACH: portal services, not Telgoo5.
- USPS: done in both (portal `UspsAddress.php`, BSS `App\Addresses\Usps`).

## 5. Portal → BSS API (the integration)

The portal stops calling Telgoo5 and carriers; it calls the BSS API (one signed key per system, Settings → Integrations → API clients). Needed:

| BSS API | Replaces | Status |
|---|---|---|
| Plans / catalog for a dealer, with prices and taxes (quote) | plan_list, payment_details | 🟡 plan API ✅; dealer catalogs + quote ⬜ |
| SIM / device / coverage checks | get_inventory_sim_detail, check_esn_status, check_device_compatibility, check_service_availability | 🟡 SIM lookup API ✅ |
| Activate (new number, port-in, eSIM, multi-line) | create_prepaid_postpaid_customer_v2, assign_esim | ⬜ |
| Top up / renew / change plan (one line or many) | add_wallet, AddWallet XML, change_plan, Bulk Top Up | ⬜ |
| Line lookup (status, plan, expiry, wallet, usage, Wi-Fi Calling) | customer_info, line_inquiry, get_usage | ⬜ |
| Line changes (SIM, number, address, voicemail, Wi-Fi Calling, suspend / restore) | sim_swap, mdn_change, change_address, vm_reset, change_feature | ⬜ |
| Port-in status and fixes | query_portin, update_portin | ⬜ |
| Webhooks back to the portal (activation finished, port-in done, line suspended) | portal crons (LineWatch, PortinResolution) | ⬜ |

## 6. Moving the customers

1. Data from Telgoo5: full export (customers, lines, enrollment IDs, plans, expiry, wallet balances, PINs, autopay,
   family links) ⏳ owner to request; checked against PWG's MDN snapshot.
2. BSS import (dry run, then apply), line by line reconciliation report.
3. Cut-over per batch: stop Telgoo5's renewal of the line, BSS takes the clock (same expiry), portal routes the line
   to the BSS. Never renewed twice, never missed.
4. AT&T (BlueConnects) lines last, after their connection is decided.
5. Telgoo5 off: final export kept; portal code for Telgoo5 removed (ops scripts too).

## Owner answers and the PWG snapshot (Dec 8 2026)

- **Telispire: no lines.** **BlueConnects (AT&T): 13 lines.** **PWG: 2,768 ACTIVE + 29 RESTRICTED = 2,797 live lines.**
- PWG MDN snapshot of Dec 8 2026 (4,571 rows incl. 1,774 deactivated; never committed, customer data) has per line:
  MDN, SIM, PWG subscriber ID, a 7–9 digit customer account (one per live line, no repeats), plan code and debit
  plan, PWG cost plan (billing code), activation date, current plan start / expiry, balances, city / state / ZIP, last
  usage. **No name, street address, phone, email or PIN**: those come from Telgoo5 (or the customers).
- No family links at PWG (Parent_Customer_Account is 0 for every line): families exist only in Telgoo5.
- Live lines by plan: 2,682 on 511 / G01POOL500 (1GB), ~58 on 512 (2GB), the rest on 501–507; 2 on 610 / M04SUSPEND.
  13 live lines have no plan expiry date (to check). 9 numbers appear twice in the history (reused numbers).
- Matching to Telgoo5: by MDN and SIM (both certain), then the customer account number (expected to be Telgoo5's
  account; to confirm on a few lines).
- Autopay: a Telgoo5 report says who is on autopay; the cards are tokenized in the **PayPal Payflow Pro** gateway.
  **The Payflow Pro account is EcoMobile's own** (owner, Dec 8 2026), so the BSS can charge the saved cards itself with
  Payflow **reference transactions** (TRXTYPE=S, ORIGID = the PNREF of an earlier transaction on that card): no card
  number ever reaches the BSS. Needed per autopay customer: the PNREF of their last successful charge, matched to the
  line (Telgoo5 autopay report, or Payflow Manager's transaction report if Telgoo5 put the MDN or account in COMMENT1 /
  COMMENT2). Reference transactions work for 12 months after the original one by default (PayPal can extend it); each
  new charge gives a new PNREF to use next time. Payflow API credentials (PARTNER, VENDOR, USER, PWD) go in
  Settings → Integrations, never in chat.
- Telgoo5 **Autopay Report** (Dec 8 2026, never committed): 426 rows, Telgoo5 customer ID, masked card (last 4 only),
  MDN, address, autopay setup date, plan expiry, created by / source, account status. **No Payflow token (PNREF).**
  Account status: 25 Active, 1 Suspend, 398 Inactive (old accounts still marked autopay). Of the 25 Active, **19 match a
  live PWG line by MDN**; 6 are not in the PWG snapshot (to check: AT&T / BlueConnects, or moved numbers). The Telgoo5
  customer ID (3–5 digits) is **not** PWG's customer account (7–9 digits): match by MDN. One row is malformed (shifted
  columns). So autopay concerns about **20–25 live customers**: their PNREF comes from Payflow Manager's transaction
  report (last approved charge per card), or they re-enter the card once.

## Workstreams (owner, Dec 8 2026)

| # | Workstream | In the BSS today | To build | Needed from the owner |
|---|---|---|---|---|
| 1 | Wallet, payments, Payflow Pro (autopay, top-ups, renewals, refunds) | top-up → renew / change plan | ledger per line, Payflow client (sale, reference sale, refund, void), autopay job, receipts | Payflow API user for the BSS; PNREFs of the ~20–25 autopay customers |
| 5 | **SIM inventory, physical and eSIM** | SIMs (physical / eSIM), batches, import, reserve → used / release / check / void, SIM codes encrypted (eSIM activation code, PUKs), SIM lookup API | import of Telgoo5's inventory (stock and SIMs on lines, matched to the PWG snapshot); dealer assignment and transfers; eSIM QR / activation code on activation (PWG GetESIMProfile); stock levels and alerts; reports | Telgoo5 inventory export (physical and eSIM, with status, dealer, eSIM activation codes); how dealers receive SIMs today |
| 6 | **Notifications and lifecycle notices (SMS and email)** | none (staff emails only) | notice engine: templates per event, SMS sender, email (EcoMobile look), schedule (e.g. 3 days before expiry), opt-out, log; events: activation, payment receipt, renewal reminder, expired / suspended, restored, port-in status, autopay failed, low balance | list / screenshots of every Telgoo5 SMS and email template and when each is sent; the SMS provider to use |
| 7 | **PIN management** (own version, improved) | none (the portal uses Telgoo5 PINs: validate / redeem, prefunded PINs) | PIN batches (amount or plan), generation (random, check digit), status (new / sold / redeemed / void), assignment to dealers, sell and redeem (→ line wallet / renewal), fraud limits, reports | screens / export of Telgoo5's PIN system (pools, dealers, statuses), what to improve |
| 8 | **Porting** (port-in; port-out PIN) | ✅ Dec 8 2026 (written, to test with PWG): port-in on activation (ValidatePort → ActivatePortin on the activation plan with the billing code), port_ins with old account / PIN encrypted and erased when done, `lines:check-ports` every 15 min (QueryPortInStatus), needs-a-fix → ModifyPortIn, CancelPortIn, auto-cancel after 30 days, Port-ins page | PWG ValidatePort → ActivatePortIn → QueryPortInStatus polling → ModifyPortIn / CancelPortIn; port-in queue with fixes; port-out PIN for customers; BSS API for the portal | open port-ins in Telgoo5 at cut-over |

## Owner decisions needed

1. ~~Number of lines~~ (answered above); Telgoo5 contract end date.
2. Can Telgoo5 give the full export (item 6.1)?
3. Payments: ~~Payflow owner~~ (EcoMobile's); the PNREF per autopay customer (Telgoo5 report or Payflow report); a Payflow API user for the BSS; do PINs stay?
4. The customer notices Telgoo5 sends today.
5. AT&T: 13 BlueConnects lines: BlueConnects direct API, or move them (APEX, or to T-Mobile on PWG with a SIM change).
