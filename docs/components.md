# Components of the EcoMobile BSS/OSS

Started Dec 3 2026 with the owner. Every module the BSS will have, what it does, and in which phase it is built.
Staff-only document.

**Phases** (proposed):
- **1 = 321 launch**: what is needed to sell, run and bill a single line on 321.
- **2 = full retail**: everything a customer or dealer needs to stop using Telgoo5 for new lines.
- **3 = scale**: more aggregators, moving existing lines, IoT, analytics.

**Boundary with the dealer portal**: the portal keeps the dealer side (dealer wallet, catalogs and dealer cost,
commissions, dealer accounts and roles). The BSS keeps the customer and network side. The portal tells the BSS which
dealer made a sale; the BSS never charges a dealer.

## Map

```
 Channels:  Dealer portal · My Account · Self-activation · Partner API · (later) SMS commands / IVR
                │
         ┌──────▼──────────────────────── BSS API (signed keys, per channel) ──────────────────────────┐
         │  Customers & CRM · Lines & lifecycle · Orders & provisioning · Porting · Billing & wallet   │
         │  Catalog & pricing · Inventory · Shipments · Tickets · Notifications · Reports & reconcile │
         │  Settings · Staff users & audit · Integrations registry · Scheduler & queues                │
         └──────┬───────────────┬───────────────┬───────────────┬───────────────┬───────────────────┘
       Aggregators      Payment gateways   Messaging (SMS/email)   Tax engine     Shipping carriers
   321 · later PWG, BC  card / ACH / wallet                                       labels and tracking
```

## 1. Platform

| Module | What it does | Phase |
|---|---|---|
| **Settings** | **Built (Dec 4 2026): Settings → Security.** System settings in the database, changed on a staff page with history (who, when, why): brand, time zone, grace periods, renewal times, reminder days, default eSIM aggregator per network, feature switches. No setting needs a deploy. | 1 |
| **Staff users, roles, groups and audit** | Staff sign-in with two-factor (live), permissions per action, roles, groups (teams), money limits, four-eyes approvals, audit and access logs. Scope: `docs/access-control.md`. | 1 |
| **BSS API** | The API the portal, My Account and self-activation call. One signed key per channel, rate limits, request IDs, versioned (`/api/v1`). Returns plain results, never aggregator field names. | 1 |
| **Integrations registry** | One place listing every outside service (aggregators, IoT suppliers, payment gateways, SMS, email, tax): on / off, test / live, health, last error. Keys stay in Secret Manager; the page shows only that a key is set. | 1 |
| **Scheduler and queues** | Renewals, reminders, port checks, reconciliation and imports run as queued jobs with retries, visible on a staff page (running, failed, retry). | 1 |
| **Outbound webhooks** | The BSS tells the portal and the customer sites when something changes (port complete, line suspended, payment failed), so they do not have to ask. | 2 |

## 2. Network: aggregators and carriers

| Module | What it does | Phase |
|---|---|---|
| **Supplier interface** | One set of operations every aggregator adapter provides: activate, port in, suspend, restore, deactivate, reactivate, change plan / product, adjust balance, usage, change SIM / IMEI / number, E911, device and coverage check, SIM status. | 1 |
| **321 adapter** | 321's API v1. transaction-id on every call, result / warning / error handling, safe retries, rate limit, call log. A test version answers like 321 without calling it. | 1 |
| **PWG and BlueConnects adapters** | Direct connection to the other aggregators (owner: "eventually"). | 3 |
| **IoT suppliers** | Owner, Dec 3 2026: **several IoT suppliers / carriers, each with its own API**. Each gets an adapter behind the same supplier interface; the interface declares what each supplier can do (data-only, pooled data, SMS, eSIM), so the BSS only offers what that supplier supports. | 3 |
| **Aggregator notifications** | Receives events the aggregator sends (port-out, threshold, device change), or polls when it sends none (321 to confirm). | 1 |
| **Device and coverage checks** | IMEI compatibility, eSIM / VoLTE / Wi-Fi Calling support, blacklist, coverage by address. | 1 |
| **Number management** | Pick area code / number (NGP), change number, number history per line. | 1 (basic) |
| **Wi-Fi Calling and E911** | Address validation, E911 address per line, Wi-Fi Calling on / off. | 1 |

## 3. Catalog and pricing

| Module | What it does | Phase |
|---|---|---|
| **Plans and plan settings** | Retail plans: price, period (30 days / month), data / talk / text, high-speed amount, hotspot, international, eSIM allowed, renewal rules. One plan code per aggregator that carries it, plus "eSIM goes to" per network. Shared with the portal's catalog (the portal keeps dealer cost). | 1 |
| **Add-ons and top-ups** | Data top-ups, international packs, hotspot: price and the aggregator product / bucket behind each. | 1 (data top-up) / 2 |
| **Family plans** | Owner, Dec 3 2026: **one payment, one synced renewal date for all lines, discounts for multiple lines, shared balances**. Owner, Dec 3 2026: the **network keeps the shared pool** (321 has `QueryPoolUsage`; to confirm with 321), so all lines of a family are on the same aggregator. A line joining mid-cycle is **pro-rated** to the family's renewal date. Discounts are set **by number of lines and by plan**. | 2 |
| **Multi-line plans** | Same as family (one payment, one synced renewal, pro-rated joins, discounts by number of lines and by plan) but **each line keeps its own balance**, and **lines on different networks / aggregators can be on one account** (e.g. a T-Mobile line and an AT&T line). | 2 |
| **Coupons, discounts and promotions** | Codes (amount or %; first month, N months, forever), limits per customer / per code, start / end dates, which plans and channels; automatic promotions (e.g. port-in credit). | 2 |
| **Taxes and fees** | Owner, Dec 3 2026: **integrate a tax service**. Telecom taxes and regulatory fees on retail charges (state and local sales / telecom tax, E911 fees, USF if it applies), by the customer's address; tax shown on receipts and in tax reports. Not chosen yet; candidates to compare: Avalara (Communications), CCH SureTax, Vertex, CereTax. | 1 |
| **IoT plans** | Data-only, pooled data, per-device pricing. | 3 |

## 4. Customers and CRM

| Module | What it does | Phase |
|---|---|---|
| **Customer and account** | Customer (person or business), account (who pays), addresses (billing, shipping, E911), contacts, language, which dealer brought them. | 1 |
| **Lines (subscriptions)** | Each line: number, SIM / eSIM, IMEI, plan, aggregator, network, status, paid-until date, history. Single line in phase 1; family and multi-line in phase 2. | 1 |
| **Customer 360 (staff page)** | One page for a customer: lines, wallet, payments, orders, ports, tickets, notifications sent, notes, audit. | 1 |
| **Notes and tags** | Staff notes on customers and lines; tags (VIP, fraud watch). | 1 |
| **Consent and privacy** | SMS / email consent (TCPA), marketing opt-out, CPNI rules (who may see / change an account), data export and deletion requests. | 1 (consent) / 2 |
| **Account and port-out PIN** | The customer's account PIN (support checks) and number-transfer PIN, with reset. | 1 |

## 5. Orders, provisioning and porting

| Module | What it does | Phase |
|---|---|---|
| **Orders** | Every request is an order with steps and a status (new line, port-in, plan change, SIM change, reactivation), so a half-finished activation can be continued or given up cleanly, never lost. | 1 |
| **Activation** | Physical SIM (the SIM decides the aggregator) and eSIM (the plan decides; next free eSIM reserved in one locked step); payment taken, line activated, plan period started. "Give up on a line" refunds and frees the SIM. | 1 |
| **Port-in** | Eligibility check, create, follow status, fix rejections (wrong account / PIN), cancel; reminders to the customer and dealer. | 1 |
| **Port-out** | Port-out validation against our PIN, mark the line ported out, stop renewals, final wallet handling. | 1 |
| **SIM / device / number changes** | ChangeSIM (incl. physical ↔ eSIM), ChangeIMEI, ChangeMSISDN, with fees if any. | 1 (SIM, IMEI) / 2 |

## 6. Billing, payments and wallet

| Module | What it does | Phase |
|---|---|---|
| **Customer wallet (ledger)** | Every credit and debit as a row that is never edited; the balance is their sum. Credits: payments, refill PINs, refunds, promotions. Debits: renewals, add-ons, fees. | 1 |
| **Renewal engine** | Each line's paid-until date; on the day: take the plan price from the wallet (or AutoPay), renew at the aggregator, extend the date. Not enough money: grace period → suspend → deactivate after N days (settings). Family plans renew from the parent. | 1 |
| **Payment gateways** | Owner, Dec 3 2026: **Stripe, Authorize.net, PayPal Payflow Pro, Fortis and CardPointe**. One gateway interface (charge, refund, void, save card as a token, charge a saved token), one adapter per gateway; which gateway a channel uses is a setting. Card data never touches the BSS (tokens / hosted fields only, PCI). **Stripe first** (321 launch), the others in phase 2. | 1 (Stripe) / 2 (the rest) |
| **AutoPay** | Saved payment method; charge before the renewal date; retries and reminders when a charge fails (dunning). | 2 |
| **Receipts and statements** | A receipt for every payment and renewal (with tax); monthly statement for business accounts. | 1 (receipts) |
| **Refunds and adjustments** | Staff refunds and credits with reason and approval limits per role. | 1 |

## 6b. TSP real-time recharge (RTR) (owner, Dec 3 2026) — phase 2

TSPs (third-party prepaid distributors) recharge EcoMobile lines in real time from their own portals and stores, through
a **partner API**: one key per TSP, allowed only to look up a number (plan, amount due) and to top up / recharge it.

| Module | What it does | Phase |
|---|---|---|
| **Partner API (RTR)** | Validate a phone number (is it EcoMobile, which plans / amounts), recharge (wallet amount or a plan), check a transaction, reverse within minutes if allowed. Signed requests, one request ID per recharge (never charged twice). | 2 |
| **TSP accounts** | Each TSP: key, allowed products, commission / discount, credit limit or prepaid deposit, daily limits, IP allow-list. | 2 |
| **TSP settlement** | Daily statement per TSP (recharges, reversals, commission), balance / invoice, reconciliation against the TSP's report. | 2 |

## 6a. PIN vouchers (owner, Dec 3 2026) — phase 2

Prepaid PINs **sold to TSPs** (third-party prepaid distributors). EcoMobile generates them and **e-mails the TSP the file**
(encrypted, password sent separately; see `docs/access-control.md`). The TSP loads them into its own portal; dealers pull
a PIN there and redeem it on EcoMobile (dealer portal, My Account, self-activation).

| Module | What it does | Phase |
|---|---|---|
| **Generate** | Create PINs in **lots** and **batches** (a lot holds batches): how many, value, what they can be used for, **expiry date**, PIN length and format. Random, never sequential; each PIN unique across all lots. | 2 |
| **What a PIN pays for** | Add wallet (an amount), add / change plan (a set plan), data top-up, international (ILD), new activation. Set per batch. | same |
| **Assign** | Assign a lot / batch to the TSP it was sold to (and, where needed, a PIN to a customer). Reports show sales and redemptions per TSP. | same |
| **Validate** | Check a PIN without using it: valid / used / expired / turned off, what it is for and its value. Failed attempts are limited per caller to stop guessing. | same |
| **Redeem** | Use a PIN once, in one locked step (two redemptions of the same PIN can never both succeed), then credit the wallet or apply the plan / top-up / ILD / activation. | same |
| **Turn off / on** | Turn off one PIN, a batch or a whole lot (lost, stolen, recalled), and back on. | same |
| **Export** | Staff export of a batch's PINs for printing or delivery, logged; PINs are stored encrypted (plus a hash for look-up), never shown in logs. | same |
| **Reports** | Generated / assigned / redeemed / expired / turned off, by lot, batch, value, customer, date; outstanding value (money the PINs still represent). | same |

## 7. Lifecycle and notifications

| Module | What it does | Phase |
|---|---|---|
| **Line lifecycle** | States: reserved → pending (port) → active → grace → suspended → deactivated / ported out; reactivate. Every change logged with who / why. | 1 |
| **Notification engine** | Sends SMS and email from templates (EcoMobile brand, English / Spanish), records every message, respects consent. Owner, Dec 3 2026: **SMS through the aggregator's API when it has one (321 SendSMS), otherwise Twilio**. Email through the portal's provider (Mailgun / SendGrid). | 1 |
| **Lifecycle notifications** | Welcome, activation done, port status, renewal reminder (e.g. 3 days and 1 day before), renewed, payment failed, low balance, data almost used, suspended, about to be deactivated, win-back. Each one switched on / off and timed in Settings. | 1 (main ones) / 2 |

## 8. Inventory, shipments and fulfilment

| Module | What it does | Phase |
|---|---|---|
| **SIM and eSIM inventory** | Import each aggregator's SIM and eSIM files; ICCID → aggregator, network, type, batch; status (in stock, reserved, used, check, void); the eSIM pool. | 1 |
| **SIM assignment to dealers** | Assign SIMs down the dealer chain, lock a SIM to a dealer, SIM-based incentive wherever it is activated. | 2 |
| **Device inventory** | Phones and hotspots sold by EcoMobile: model, IMEI, cost, status. | 3 |
| **Shipments** | Owner, Dec 3 2026: **EcoMobile ships internally**. A fulfilment queue for orders that need a SIM or device (My Account, self-activation, website, dealer SIM orders): pick, pack, which ICCIDs went in the box, tracking number, delivered; returns. | 2 |
| **Shipping integrations** | Optional later: print labels and follow tracking through a shipping service (e.g. ShipStation, EasyPost, USPS / UPS). | 3 |

## 9. Support

| Module | What it does | Phase |
|---|---|---|
| **Tickets** | Cases from customers, dealers and staff, linked to the customer / line / order; status, owner, notes, SLA; the aggregator's ticket number and our transaction-id kept on the case. | 2 |
| **CSR tools** | Line inquiry (live status at the aggregator), reset voicemail, cancel device location, resend eSIM QR, change PIN, with every action in the audit log. | 1 |

## 10. Reports and reconciliation

| Module | What it does | Phase |
|---|---|---|
| **Operational reports** | Activations, ports, renewals, suspensions, churn, active lines by plan / aggregator / dealer, eSIM pool levels. | 1 |
| **Finance reports** | Revenue, wallet balances (money owed to customers), payments by gateway, refunds, tax collected. | 1 |
| **Aggregator reconciliation** | Our active lines and plan codes vs the aggregator's invoice, line by line: billed but not ours, ours but not billed, wrong plan. | 1 |
| **Payment reconciliation** | Gateway settlements vs our payments. | 2 |
| **Exports and data warehouse** | CSV exports; later a reporting database (e.g. BigQuery) for dashboards. | 1 (CSV) / 3 |

## 11. Moving off Telgoo5

| Module | What it does | Phase |
|---|---|---|
| **Line migration** | Moving existing lines from Telgoo5 to the BSS (with PWG / BlueConnects direct): customers, wallets, paid-until dates, history. Separate decision. | 3 |

## Answered by the owner (Dec 3 2026)

Tax: integrate a tax service · Gateways: Stripe, Authorize.net, Payflow Pro, Fortis, CardPointe · SMS: aggregator API,
else Twilio · PINs: PIN vouchers (section 6a) · Shipping: internal · IoT: several suppliers, different APIs · Family:
one payment, synced renewal, multi-line discounts, shared balances; multi-line: same without shared balances.

Second round: multi-line can mix networks · tax service not chosen (compare Avalara, CCH SureTax, Vertex, CereTax) ·
Stripe first · PIN vouchers phase 2, sold to TSPs · mid-cycle joins pro-rated · discounts by line count and by plan ·
shared pool kept by the network.

## Open questions

1. **PIN vouchers**: PIN length / format, and how TSPs receive them (file, or an API they call)?
2. **Tax service comparison**: when the owner wants it.
