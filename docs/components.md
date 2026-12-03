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
| **Settings** | System settings in the database, changed on a staff page with history: brand, time zone, grace periods, renewal times, reminder days, default eSIM aggregator per network, feature switches. No setting needs a deploy. | 1 |
| **Staff users, roles and audit** | Staff logins (MVNO, CSR, finance, inventory), roles and permissions, two-factor sign-in. Every change by staff or the system is written to an audit log (who, what, before / after). | 1 |
| **BSS API** | The API the portal, My Account and self-activation call. One signed key per channel, rate limits, request IDs, versioned (`/api/v1`). Returns plain results, never aggregator field names. | 1 |
| **Integrations registry** | One place listing every outside service (aggregators, gateways, SMS, email, tax, shipping): on / off, test / live, health, last error. Keys stay in Secret Manager; the page shows only that a key is set. | 1 |
| **Scheduler and queues** | Renewals, reminders, port checks, reconciliation and imports run as queued jobs with retries, visible on a staff page (running, failed, retry). | 1 |
| **Outbound webhooks** | The BSS tells the portal and the customer sites when something changes (port complete, line suspended, payment failed), so they do not have to ask. | 2 |

## 2. Network: aggregators and carriers

| Module | What it does | Phase |
|---|---|---|
| **Supplier interface** | One set of operations every aggregator adapter provides: activate, port in, suspend, restore, deactivate, reactivate, change plan / product, adjust balance, usage, change SIM / IMEI / number, E911, device and coverage check, SIM status. | 1 |
| **321 adapter** | 321's API v1. transaction-id on every call, result / warning / error handling, safe retries, rate limit, call log. A test version answers like 321 without calling it. | 1 |
| **PWG and BlueConnects adapters** | Direct connection to the other aggregators (owner: "eventually"). | 3 |
| **IoT aggregator(s)** | Data-only lines for devices (trackers, routers, telematics), when EcoMobile adds an IoT supplier. | 3 |
| **Aggregator notifications** | Receives events the aggregator sends (port-out, threshold, device change), or polls when it sends none (321 to confirm). | 1 |
| **Device and coverage checks** | IMEI compatibility, eSIM / VoLTE / Wi-Fi Calling support, blacklist, coverage by address. | 1 |
| **Number management** | Pick area code / number (NGP), change number, number history per line. | 1 (basic) |
| **Wi-Fi Calling and E911** | Address validation, E911 address per line, Wi-Fi Calling on / off. | 1 |

## 3. Catalog and pricing

| Module | What it does | Phase |
|---|---|---|
| **Plans and plan settings** | Retail plans: price, period (30 days / month), data / talk / text, high-speed amount, hotspot, international, eSIM allowed, renewal rules. One plan code per aggregator that carries it, plus "eSIM goes to" per network. Shared with the portal's catalog (the portal keeps dealer cost). | 1 |
| **Add-ons and top-ups** | Data top-ups, international packs, hotspot: price and the aggregator product / bucket behind each. | 1 (data top-up) / 2 |
| **Family plans and multi-line** | One account, several lines: a parent who pays, per-line discounts (2nd line, 3rd line…), shared or separate data, one renewal date or one per line. | 2 |
| **Coupons, discounts and promotions** | Codes (amount or %; first month, N months, forever), limits per customer / per code, start / end dates, which plans and channels; automatic promotions (e.g. port-in credit). | 2 |
| **Taxes and fees** | Telecom taxes and regulatory fees on retail charges (state and local sales / telecom tax, E911 fees, USF if it applies), by the customer's address. Through a tax engine (e.g. Avalara, CCH SureTax); tax shown on receipts and in tax reports. | 1 (to decide) |
| **IoT plans** | Data-only, pooled data, per-device pricing. | 3 |

## 4. Customers and CRM

| Module | What it does | Phase |
|---|---|---|
| **Customer and account** | Customer (person or business), account (who pays), addresses (billing, shipping, E911), contacts, language, which dealer brought them. | 1 |
| **Lines (subscriptions)** | Each line: number, SIM / eSIM, IMEI, plan, aggregator, network, status, paid-until date, history. Single line in phase 1; family and multi-line in phase 2. | 1 |
| **Customer 360 (staff page)** | One page for a customer: lines, wallet, payments, orders, ports, tickets, notifications sent, notes, audit. | 1 |
| **Notes and tags** | Staff notes on customers and lines; tags (VIP, fraud watch). | 1 |
| **Consent and privacy** | SMS / email consent (TCPA), marketing opt-out, CPNI rules (who may see / change an account), data export and deletion requests. | 1 (consent) / 2 |
| **PIN management** | Account PIN (to verify the customer for support), port-out PIN (number transfer PIN) with reset and expiry, and refill PINs (prepaid cards sold in stores: batches, value, redeemed by whom). Which ones EcoMobile needs: owner to confirm. | 1 (account and port-out PIN) / 2 (refill PINs) |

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
| **Payment gateways** | Card and bank payments through gateway adapters. The portal already uses Stripe, Fortis and Plaid (ACH); the BSS uses the same or chosen ones. Card data never touches the BSS (tokens only, PCI). | 1 (one gateway) |
| **AutoPay** | Saved payment method; charge before the renewal date; retries and reminders when a charge fails (dunning). | 2 |
| **Receipts and statements** | A receipt for every payment and renewal (with tax); monthly statement for business accounts. | 1 (receipts) |
| **Refunds and adjustments** | Staff refunds and credits with reason and approval limits per role. | 1 |

## 7. Lifecycle and notifications

| Module | What it does | Phase |
|---|---|---|
| **Line lifecycle** | States: reserved → pending (port) → active → grace → suspended → deactivated / ported out; reactivate. Every change logged with who / why. | 1 |
| **Notification engine** | Sends SMS and email from templates (EcoMobile brand, English / Spanish), records every message, respects consent. SMS through an SMS provider or the aggregator's SendSMS; email through the portal's provider (Mailgun / SendGrid). | 1 |
| **Lifecycle notifications** | Welcome, activation done, port status, renewal reminder (e.g. 3 days and 1 day before), renewed, payment failed, low balance, data almost used, suspended, about to be deactivated, win-back. Each one switched on / off and timed in Settings. | 1 (main ones) / 2 |

## 8. Inventory, shipments and fulfilment

| Module | What it does | Phase |
|---|---|---|
| **SIM and eSIM inventory** | Import each aggregator's SIM and eSIM files; ICCID → aggregator, network, type, batch; status (in stock, reserved, used, check, void); the eSIM pool. | 1 |
| **SIM assignment to dealers** | Assign SIMs down the dealer chain, lock a SIM to a dealer, SIM-based incentive wherever it is activated. | 2 |
| **Device inventory** | Phones and hotspots sold by EcoMobile: model, IMEI, cost, status. | 3 |
| **Shipments** | Orders from My Account / self-activation / the website that need a SIM or device shipped: pick, pack, label, tracking number, delivered; returns. | 2 |
| **Shipping integrations** | Labels and tracking through a shipping service (e.g. ShipStation, EasyPost, USPS / UPS directly). | 2 |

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

## Questions for the owner

1. **Tax**: how are taxes and fees handled today (does Telgoo5 calculate them, or are prices tax-included)?
2. **Payment gateways**: which one(s) for customers on the BSS: Stripe, Fortis, another?
3. **SMS provider**: which one today for customer texts (or none)? 321 also offers SendSMS to its own subscribers.
4. **PIN management**: account PIN, port-out PIN, refill PIN cards in stores: which ones?
5. **Shipments**: who ships SIMs today, and with which service?
6. **IoT**: what kind of IoT products (trackers, routers, cars), and through which supplier?
7. **Family plans**: how do they work today in Telgoo5 (one renewal date, parent pays, discounts per line)?
