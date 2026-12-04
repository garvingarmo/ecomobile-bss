# Carrier structure: scope

Started Dec 3 2026 with the owner. One standard structure for every carrier connection, so adding a carrier means
filling in the same record and writing one adapter. Staff-only. Status: **proposal**; *(owner)* = decision needed.
Plans that EcoMobile sells, and how they map onto carriers: `docs/plan-structure.md`.

**Words used.** *Network* = the mobile network a customer is on (T-Mobile, AT&T). *Carrier* (in the BSS: *supplier*)
= the company the BSS connects to for a network: today the aggregators (MVNAs) PWG, BlueConnects, 321; later IoT
suppliers. Dealers and customers only ever see the network.

## 1. The carriers

| Code | Name | Network | Kind | Platform behind it | API | Reached today through | BSS status |
|---|---|---|---|---|---|---|---|
| `pwg` | PWG | T-Mobile | MVNA | Telgoo5 (MVNA instance) | XML over HTTPS POST (PWG API doc 10/23/2023) | Telgoo5 ECO; BSS lookups live since Dec 3 2026 | **Live: lookups**; changes to build |
| `321` | 321 Communications | T-Mobile | MVNA | 321's own BSS/OSS | JSON REST, `/api/tmo/v1/*`, OpenAPI 3.0.1 (321 API v1) | — (new) | **Onboarding**: adapter built, answers pending (`docs/321-checklist.md`) |
| `bc` | BlueConnects | AT&T | MVNA | Telgoo5 (MVNA instance) | JSON over HTTPS POST, API guide v2.3 | Telgoo5 ECO | **Planned** (direct later) |
| *iot-…* | IoT suppliers (several) | various | IoT supplier | each their own | each their own | — | **Planned** (phase 3) |

Telgoo5 ECO is not a carrier: it is EcoMobile's current BSS. A SIM whose carrier is "handled by Telgoo5" keeps going
through the portal's existing path until it is moved (decision 2).

## 2. The standard carrier record

Every carrier has the sections below, kept in the database and edited on a staff page (Settings → Carriers), except
secrets (server `.env` / Secret Manager, never on a page) and the adapter code itself.

### 2.1 Identity and status

| Field | Meaning |
|---|---|
| Code, name | Internal only (e.g. `pwg`, "PWG") |
| Networks | Which networks it gives access to (one or more) |
| Kind | MVNA, IoT supplier, direct carrier |
| Handled by | `bss` or `telgoo5` (per carrier now; per SIM batch when a carrier is part-moved) |
| **Status** | `planned` → `onboarding` → `sandbox` → `live` → `paused` → `retired`. Only `live` carriers receive real orders. While a carrier is `paused` **or its API is down**, requests are **stored and queued**, then processed when it is back (owner, Dec 3 2026; see 2.12) |
| Go-live date, contract reference, account / CLEC IDs (non-secret) | |
| Contacts | Support desk, escalation, account manager, hours, how to open a ticket (always quote our transaction ID) |

### 2.2 Environments (live / sandbox)

| Field | Meaning |
|---|---|
| Environments available | Sandbox, live, or live only (PWG and 321's document show live only) |
| Active environment | `sandbox` or `live`; switching to live is a four-eyes change |
| Per environment | Base URL; credential *names* (e.g. `SUPPLIER_PWG_TOKEN`), never values; IP allow-list status (our IP registered?); TLS verification on / off (PWG: off, accepted); test SIMs / numbers |
| Driver | `fake` (answers like the carrier, no calls), `live` |

### 2.3 API settings

| Setting | PWG | 321 | BlueConnects |
|---|---|---|---|
| Protocol | XML POST, one URL, `<request type="…">` | JSON POST per endpoint | JSON POST, `wholeSaleApi.session` + `requestType` |
| Authentication | CLEC id, username, token, PIN in each request + registered IP | `client-id`, `client-api-key` headers | userName, token, PIN in each request + IP |
| Our request ID | Ours only (no header) | `transaction-id` header (idempotency to confirm) | Ours only |
| Rate limit | 8 transactions/s per MVNO (shared with Telgoo5 and the portal) | To confirm | 8 transactions/s per IP |
| Timeouts | Query 15 s, change 60 s (settings) | Query 20 s, change 60 s | to set |
| Retries | Queries only | Queries only | Queries only |
| Failure format | `status="failure"` + `errors/error/code,message` | HTTP 200 + `data.error`; `result[].status` SUCCESS / WARNING / ERROR | Error codes 99–921 (527 in progress, 909 MDN not ours, 910 SIM not ours, 921 too many attempts) |
| Maintenance windows | to collect | to collect | to collect |

Plus, for every carrier: an **error-code table** (carrier code → plain meaning → retry allowed? → what staff see →
what dealers see), filled as codes are met.

### 2.4 Functions (what the carrier can do)

The BSS's standard functions, and the carrier's call for each. Empty = not offered (or not documented yet).

| Standard function | PWG | 321 | BlueConnects |
|---|---|---|---|
| SIM status | QuerySIM ✅ live | QuerySIM | validateSIM |
| Device check | QueryDevice | QueryDevice, QueryIMEI, QueryDeviceUnlockStatus | validateDevice |
| Coverage | GetCoverage, GetCoverage2 | CheckNetworkCoverage (incl. 5G) | getCoverageInfo |
| Line details | GetServiceInfo ✅ built | SubscriberInquiry | subscriberInquiry |
| Balance / usage | GetServiceInfoOnlyOcs, QueryUsage | QuerySubscriberUsage, QueryPoolUsage | (in inquiry) |
| Activate | Activate (ESN/SIM + customer) | ActivateSubscriber / …WithAddress | activateNewSubscriber (**async**) |
| eSIM profile / QR | GetESIMProfile | QueryeSIMProfileStatus (QR delivery to confirm) | getESIM, getRSPESIM, eSIMProfiles, eSimDeviceDetails, resendOTAProfile |
| Buy / renew plan | Purchase a Plan, Cancel Purchase | (to confirm: renewal model) | purchasePlan (top-up), updateAirtimeExpiry |
| Change plan | ChangePlan | Products (ReplaceProduct) | changePlan, changeBillingCode |
| Add / remove feature (SOC) | AddWFC, … | Products (Add / Remove), QueryProducts | updateServicePackage |
| Adjust balance | AdjustBalance (single / multiple / shared) | AdjustBalance (A additional / B base) | |
| Suspend / restore (hotline) | WirelessHotline / RemoveHotline | SuspendSubscriber / RestoreSubscriber | suspendSubscriber / restoreSubscriber, suspendService / restoreService |
| Deactivate / reactivate | Disconnect / Reconnect | DeActivateSubscriber / ReActivateSubscriber | deactivateSubscriber / reactivateSubscriber |
| Change SIM | SwapESN | ChangeSIM | swapSIM |
| Change IMEI | (DeviceSwapNotification) | ChangeIMEI | swapIMEI |
| Change number | SwapMDN | ChangeMSISDN | swapMSISDN |
| E911 / Wi-Fi Calling | Update E911 Address, Add WFC | UpdateE911Address, ProductsWithAddressUpdate | (to check) |
| Address validation | | ValidateAddress | |
| Port-in | ValidatePort, ActivatePortIn, QueryPortInStatus, ModifyPortIn, CancelPortIn, PortinWithChangeMSISDN | CheckPortInEligibility, CreatePortIn (ByPlanSOC), QueryPortInStatus, UpdatePortIn, CancelPortIn | validatePortIn, portIn, queryPortIn, updatePort, cancelPortIn, inquirePort |
| Port-out | ValidatePortOutEligibility, Partner Portout Validation | PortOutValidation, PortOutDeactivation | portOut + notifications |
| Family / pooled lines | Add / Remove Line Parent and Child | QueryPoolUsage (pool model to confirm) | |
| Voicemail | Voicemail Password Reset, Change Voicemail Language | ResetVMPassword | resetVoicemailPassword |
| SMS to the line | | SendSMS | sendSMS |
| Network tools | QueryHLR, CancelDeviceLocation | CancelDeviceLocation, QueryNetwork | confirmHLRRegistration, netIPInquiry |
| Plan list | (from onboarding profile) | QueryPhonePlans, GetActivePlanSOC | getVendorPlans, getBillingCode |
| Other | | QueryCIM, NGPInquiry, ManagePhoneList, UpdateLabel | updateCallForward, updateSubscriberProfile |

Per function the record also holds: **on / off** for EcoMobile (a function can exist but be switched off), **sync or
async**, **changes something?** (never retried blindly), **min role** to use it on the staff site.

### 2.5 Async settings and notifications

| Setting | Meaning |
|---|---|
| Async functions | Which answer later (BlueConnects: activation result to a `returnUrl`) |
| Callback URL | Ours, per carrier (e.g. `https://bss.ecomobile.com/api/carriers/bc/notify`), signed / IP-checked |
| Notifications received | Port-out, port-out deactivation, device change (new IMEI), usage threshold, activation result… (BlueConnects sends all four; PWG has DeviceSwapNotification; 321 to confirm) |
| Polling fallback | When a carrier does not notify: what to poll (port status, line status), how often, for how long |
| Timeouts | How long to wait for an async answer before staff are alerted |

### 2.6 Carrier plans (their catalog)

One row per carrier plan, kept in sync (API where the carrier has a plan list; otherwise entered from the onboarding
profile):

| Field | Meaning |
|---|---|
| Carrier plan code / id | PWG plan ID, 321 `plan_soc`, BlueConnects plan / billing code |
| Name (carrier's) | Internal only |
| Allowances | Data total, high-speed data, talk, text, hotspot, international, in the carrier's units (+ converted) |
| Validity | Days / monthly; whether the carrier enforces expiry (PWG, BlueConnects: yes; 321: to confirm) |
| eSIM allowed, BYOD allowed | |
| Pool / family capable | |
| Wholesale cost | Monthly price, effective from / to (history kept) |
| Status | Live at the carrier / retired; new plans arrive **unconfirmed** until staff confirm (as in the portal today) |
| Area limits | ZIP / state restrictions if any |

### 2.7 Features (SOC codes)

| Field | Meaning |
|---|---|
| SOC / feature code | e.g. Wi-Fi Calling, hotspot, international, roaming block, voicemail, data throttle |
| Kind | Standard EcoMobile feature it represents (`wifi_calling`, `hotspot`, `intl_calling`, `voicemail`, `roaming_block`, `throttle`, …) |
| Default at activation | On / off |
| Rules | Needs (WFC needs an E911 address); excludes (two throttles); order (e.g. send OFF before ON where the carrier needs it) |
| Cost | Wholesale cost if any |
| Add / remove call | Which function adds / removes it |

### 2.8 Defaults

Default features at activation; E911 handling (ask at activation or later); number selection (area code / NGP by ZIP);
label format sent to the carrier (our line ID); voicemail language; default plan for a port-in when the dealer does not
choose; ZIP used for plan lists.

### 2.9 Porting rules (port-in)

| Rule | Meaning |
|---|---|
| Eligibility check first | Always call the carrier's port-in check before creating the order |
| Required fields | Number, old carrier account number, PIN / passcode, name, billing address, ZIP; which are optional |
| Formats | PIN length, account number characters |
| Follow-up | Poll status every N minutes for N days, or notification |
| Rejection codes | Carrier code → plain reason → what the dealer is asked to fix |
| Resubmit | How many updates allowed; **auto-cancel after 30 days** without completion (owner, Dec 3 2026; setting per carrier) |
| Activation while porting | Temporary number or not; what happens to the SIM if the port is cancelled |

### 2.10 Port-out validation rules

| Rule | Meaning |
|---|---|
| What we check | Account number = our account ID; PIN = the customer's number-transfer PIN; name / ZIP if sent |
| Who answers | The carrier asks us (validation call) or decides itself with data we gave it |
| Deadline | Answer time |
| After a port-out | Stop renewals, mark the line ported out, final wallet handling, notify the customer and dealer, free the SIM |

### 2.11 Business rules

- **Status mapping**: carrier status → EcoMobile line status (active, suspended, hotlined, deactivated, ported out),
  per carrier.
- **Plan period**: who keeps expiry (carrier or BSS); what happens at expiry at the carrier (hotline, suspend, disconnect)
  and after how many days; number retention window; reactivation window.
- **Renewal**: function used (purchase plan / replace product / adjust balance); timing (before expiry by N hours).
- **Plan change**: immediate or at renewal; balance carry-over.
- **Sequences**: e.g. Wi-Fi Calling OFF then ON; top-up only on certain statuses (today's Telgoo5 rules); one call at a
  time where tokens are single-use.
- **Limits**: changes per day (SIM / number changes), port updates.

### 2.12 Request queue: paused carrier or API down (owner, Dec 3 2026)

Every request to a carrier is first **stored** as a carrier request (what, for which line / order, by whom, when), then
sent. When the carrier is **paused**, **unreachable** (timeouts, gateway errors) or **over its rate limit**, requests wait
in the queue and are sent when it is back. Nothing is lost.

| Rule | Meaning |
|---|---|
| Stored first | A request is saved before it is sent; its status: waiting → sending → done / refused / unclear |
| Circuit breaker | After N failures in a row the carrier is marked **down**: new requests wait instead of being tried; a test lookup every minute closes it again |
| Order | Requests for the same line go **in order** (e.g. restore before change plan); different lines in parallel up to the rate limit |
| Unclear outcome | A change whose answer never came is **not resent**: the line is looked up first, then the request is marked done or sent again |
| Expiry | Each kind of request has a "too late" time (e.g. a port-in update after the port date); expired requests go to staff |
| What the dealer / customer sees | "Being processed", never an error, with a notification when done *(owner: activations included, see below)* |
| Customers not punished | A renewal waiting because the carrier is down never suspends the line; the BSS's own expiry is extended by the delay |
| Staff page | Queue per carrier: waiting, oldest, failures, pause / resume, retry, cancel one request (recorded) |

### 2.13 Reconciliation

Invoice frequency and format; matching keys (MSISDN, ICCID, plan code, dates); what counts as a difference; who is told.

## 3. Tables (technical)

`carriers`, `carrier_environments`, `carrier_requests` (the queue), `carrier_functions`, `carrier_error_codes`, `carrier_notifications`,
`carrier_plans` (+ `carrier_plan_costs` history), `carrier_features`, `carrier_feature_rules`, `carrier_status_map`,
`carrier_port_rules`, `carrier_settings` (key / value for the rest). Secrets stay in the server's environment.
The current `config/suppliers.php` becomes the defaults for these tables.

## 4. Questions for the owner

Answered Dec 3 2026: paused / down carrier → store and queue everything; port-in auto-cancel after 30 days.

1. **Activations while a carrier is down**: queued too (dealer sees "being processed", the customer leaves the store
   without service until it goes through), or refused at once so the dealer can use another SIM?
2. **PWG and BlueConnects plan lists**: from the onboarding profiles (please share), or does Telgoo5 ECO's plan list
   already hold their codes (`telgoo5_plans`)?
3. **IoT suppliers**: names, so they can be listed (planned).

## Carrier plan formats (owner, Dec 4 2026)

Each carrier has its own plan settings. A carrier's **plan format** (`app/Carriers/PlanFormats/`) lists its fields in its
own words and options; the staff site shows that carrier's own form, keeps the values as given
(`carrier_plans.raw` = format id + values) and translates them into the standard carrier-plan columns (total data,
high-speed data, talk, texts, days, hotspot, international, rollover) that EcoMobile plans and the checks use.

- **PWG** (`pwg-1`): from PWG's online portal "Create plan". High-speed data = lowest throttle threshold (MB);
  hotspot 0 when Block tethering is on; international = long distance or roaming; Rollover = balances carry over.
  PWG's API has no plan list or plan settings call: plans are entered from the portal.
- **321, BlueConnects**: general form until their formats are added (a screenshot or export of one of their plans).

## Wholesale optimization (owner, Dec 4 2026; not built yet)

**PWG timing (owner, Dec 4 2026):** PWG invoices weekly, per day (daily average subscriber count), with a monthly
true-up of overages. Billing code changes must be done by **Thursday night, Eastern time**, and a line's code can change
**once a week**.

**Owner's example** (511 actually activates on `G01POOL500` today): plan 511 (1 GB, retail $10) on `G02POOL750` ($3.50, 750 units pooled, overage $0.005 a
unit). 1,000 lines averaging 750 units cost $3,500; averaging 850, the pool is 100,000 units over: +$500, so $4,000. If
they average 550, moving them to `G01POOL500` costs $3,000 + 50,000 units over x $0.005 = $3,250, saving $250 a month.
Break-even between pools: 500 → 750 units costs $0.50 a line for 250 units ($0.002 a unit), so moving up beats overage once
a pool averages more than 100 units over its cap. Moving a line changes two pools' averages, so the review works on the
total across pools: heavy users in a bigger pool, light users in a smaller one, each pool's average just under its cap.

A carrier whose cost is per line (PWG billing codes) can be optimized: each week the BSS reviews every line and moves
its billing code when, from the line's usage, another code would cost less.

1. **Usage per line**: from PWG's CDRs (owner, Dec 4 2026: PWG sends CDRs; they carry `BILLING_CODE`). Format and
   delivery to confirm with a sample.
2. **Cost model per code**: each billing code's rules as data (MRC, per-unit rates, included units, pooled or not,
   overage, minimum ARPU). Pooled codes are worked out per pool: MRC x daily average subscriber count, and overage
   when the pool's average use per subscriber is over the cap (contract section D).
3. **Weekly review**: minimise the **total** cost across all pools and per-use codes, not each line on its own. A pool
   costs MRC x lines + $0.005 x units over (cap x lines); a per-use code costs its rates. Light lines are often worth
   keeping in, or moving into, a bigger pool because their unused units absorb heavy users' overage (owner, Dec 4 2026):
   do **not** simply sort lines by usage into pools. Method: start from today's codes, try single-line moves and swaps,
   keep each change that lowers the total, repeat until none does. Result: a list of proposed moves with the saving.
4. **Moves**: staff approve the list (owner, Dec 4 2026: automatic only once the calculations are proven, then under a
   setting), then the BSS sends `ChangeBillingCode` per line,
   or PWG's bulk CSV, before Thursday night Eastern time; never twice for a line in a week. Every move is logged with
   the reason and saving.
5. **Report**: cost before / after per week, per code, per pool.

**Rules confirmed by the owner (Dec 4 2026):**
- Option 2 and Option 3 tiers are **chosen by EcoMobile**, and pooling is across the lines in a tier. Each Option 2 data
  size and each Option 3 tier is **its own PWG billing code** (owner, Dec 4 2026): `M02UVTXNOP` is the 1 GB size,
  `M03POOLVDU` the 650-unit tier; the others are added when PWG gives their codes. Picking a tier is picking a code.
- **Option 3 minimum ARPU $8.00**, averaged over all Option 3 lines: putting every line on the $7.25 tier is billed as
  $8.00 a line anyway. The review must keep the Option 3 average at or above $8.00 or count the shortfall as cost.
- **Talk-and-text-only customers** (owner, Dec 4 2026): many plan 511 customers use no data although their plan includes
  it. They are the candidates for per-use codes (Option 1 `M01CASUAL`). Risk: Option 1 charges $0.010 per MB, so a line
  that starts using data costs about $10.24 per GB that week, and a code changes only once a week. Rules for the review:
  move a line to a per-use code only after N weeks with no data (setting, default 4); flag a per-use line from the daily
  CDRs as soon as it uses data and move it back to its pool at the next Thursday change; show each move's saving and its
  cost if the line used 1 GB.
- **Mixing light and heavy users** (owner, Dec 4 2026). Per-unit cost of each pool: G01 $0.0060, G02 $0.0047,
  G03 $0.0033, G04 $0.0031, G05 $0.0025, against overage $0.005. Example: one 5,000-unit user alone on G01 costs $25.50,
  alone on G04 $15.50; with 7 light users (126 units) moved from G01 to G02 alongside: 8 x $3.50 = $28.00 for 5,882 units
  (cap 6,000), against 7 x $3.00 + $15.50 = $36.50 before: $8.50 saved. Few customers pay $20 or more today, so this
  matters more as heavier users grow.
- **Out-of-credit and suspended lines** (owner, Dec 4 2026). Today EcoMobile deactivates a line 5 days after its plan
  expires unpaid; PWG charges the code's rate while the line stays. A suspended line (no usage) adds its allowance to its
  pool, worth allowance x $0.005 only while the pool is over cap: net G01 $0.50 at best (never better than M04SUSPEND
  $0.50), G02 saves $0.25, G03 saves $5.00 when over cap; under cap it simply costs its MRC. So while pools are under cap
  (today), out-of-credit lines go to `M04SUSPEND` at the Thursday change (saving $2.50 a line-month on G01) and back to
  their pool the Thursday after a top-up; when a G02+ pool runs over cap, the review keeps them in (same total-cost
  rule, suspended lines = zero usage). Only lines with no recent data move to M04SUSPEND (its data is $0.03 per MB and a
  topped-up customer stays on it until the next Thursday). Keeping lines suspended longer than 5 days on M04SUSPEND costs
  $0.50 a line-month: an owner decision on win-back, using the grace settings. To confirm with PWG: hotlined lines count
  in the daily average subscriber count; a hotlined line can move to M04SUSPEND and back without affecting service.
- **Moving back on top-up (decision 32).** Each line keeps its home code; a top-up first restores the home code
  (`ChangeBillingCode`, confirmed), then buys the plan and removes the hotline. Refusal: urgent alert + retry. Daily
  check: M04SUSPEND lines not suspended or with CDR usage → alert and move back. No BSS moves to M04SUSPEND while top-ups
  still go through Telgoo5.
- **Code change with a plan change** (owner, Dec 4 2026: a code change that comes with a plan change may not be limited
  to once a week; a code-only change is). PWG's API document (Oct 2023) sends `BillingCode` only on Activate, Reconnect,
  Port-in and ChangeBillingCode, not on Purchase Plan or Change Plan. To ask PWG: can Purchase Plan / Change Plan carry
  `BillingCode` now, and is a code change made together with a plan change exempt from the once-a-week limit? If yes,
  the top-up restores the plan and the home code in one call (the safest flow for decision 32).
- **Suspend plan (decision 33).** PWG plan 888 "SUSPEND Plan" ($0, hotlined) is the PWG plan of every suspended line;
  the BSS keeps the customer's expected plan and changes the PWG plan back on payment, restoring the line's own code from
  before the suspension when the plan is unchanged (not the plan's default). Each carrier with this flow names
  its suspend plan (PWG: 888). 888's billing code: M04SUSPEND (owner, Dec 4 2026). To confirm with PWG: whether Change Plan to 888
  and back moves the billing code with it.

