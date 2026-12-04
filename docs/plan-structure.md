# Plan structure management: scope

Started Dec 3 2026 with the owner. How EcoMobile defines the plans it sells, and maps each one onto the carriers that
deliver it. Staff-only. Status: **proposal**; *(owner)* = decision needed. Carriers, their plans and features:
`docs/carrier-structure.md`.

## 1. The idea

```
EcoMobile plan ("$10 Plan")                         what dealers and customers buy (name, price, rules)
  ├─ version 3 (current), version 2 (old)           every change of price / content is a new version
  ├─ carrier mappings
  │    ├─ PWG  → plan ID 1910 + features [WFC, VM]  (physical PWG SIMs)
  │    └─ 321  → plan_soc XYZ + features [WFC]      (321 SIMs, and eSIM: "eSIM goes to 321")
  ├─ lifecycle rules (period, renewal, grace, suspend, deactivate)
  ├─ retail price (+ multi-line / family discounts, promotions)
  ├─ wholesale cost (per carrier, from the carrier plan + features)
  └─ tax settings (tax code for the tax service, fees)
```

The **portal keeps dealer catalogs and dealer cost** (decision 13): it picks from the BSS's plans and adds its own
dealer price. The BSS is the source of truth for what a plan *is*, what it costs at retail, and how it is delivered.

## 2. EcoMobile plan

| Field | Meaning |
|---|---|
| Plan code | Stable internal code (e.g. `ECO-10`) |
| Name, short description | Dealer- and customer-facing: plain words, no carrier names |
| Kind | Single line, family (shared balance), multi-line (own balances), add-on, data top-up, international, IoT, data-only |
| Networks | Which networks it can be sold on |
| Status | Draft → active → hidden (not sold, still renews) → retired (migrate customers) |
| Channels | Where it is sold: dealer portal, My Account, self-activation, API partners |
| Allowances | Talk, text, total data, high-speed data, hotspot, international; shown to customers |
| Period | 30 days or calendar month |
| Allowed for | New activation, port-in, renewal, plan change into it |
| SIM types | Physical, eSIM, BYOD |
| Display | Order in lists, badge (e.g. "Most popular"), terms text |
| Bundles | Plans that bring an add-on with them (Telgoo5's "connected plans") |

Every change to price, allowances or mappings creates a **new version**. For each change staff choose when it reaches
existing lines (owner, Dec 3 2026): **immediately**, or **at each line's next renewal**. New sales use the new version
from its start date. Changes are a four-eyes action (access control).

## 3. Carrier mapping

One row per carrier that delivers the plan:

| Field | Meaning |
|---|---|
| Carrier | `pwg`, `321`, `bc`, … |
| Carrier plan | The carrier plan (code / id) from that carrier's catalog |
| Features | Carrier features (SOCs) to add at activation, and at renewal if needed |
| eSIM route | Whether eSIM orders of this plan on this network go to this carrier ("eSIM goes to"; one per plan and network) |
| Effective from / to | So a plan can move carrier for new lines from a date |
| Checks | The mapping is valid only if the carrier plan is live and its allowances match the EcoMobile plan (warning if not) |

Rules from the owner (Dec 3 2026): physical SIM → the SIM's carrier (only plans mapped to that carrier are offered);
eSIM → the plan's eSIM route; one plan can be on several carriers; plan changes and renewals stay on the line's carrier.

## 4. Business rules

| Rule | Meaning |
|---|---|
| Plan changes | Which plans a line may move to (upgrade / downgrade lists). Each change is **immediate or at the next renewal**, chosen when it is made (owner, Dec 3 2026). "At next renewal" is stored as a **scheduled plan** on the line and applied by the renewal engine. An immediate change either **keeps the paid-until date** or **starts a new period today**. **No credit back** (owner, Dec 3 2026): the customer loses the unused days and balances of the old plan; the dealer / customer is told so before confirming |
| Advance purchase | Buy **N periods ahead** (e.g. 3 or 6 months), with an optional discount per plan (as Telgoo5's advance purchase) |
| Add-ons | Which add-ons and top-ups go with the plan; expire with the period or not |
| Family / multi-line | Min / max lines; which plans may be mixed; one renewal date; pro-rated join (owner, Dec 3 2026); shared pool at the network (family) |
| Eligibility | E.g. port-in only, new customers only, one per customer, ZIP / state limits |
| Promotions | Which coupons may apply |
| Dealer rules | Kept in the portal (catalogs, dealer cost, commissions) |

## 5. Lifecycle rules (per plan, with company defaults)

Every value below is a **setting** (owner, Dec 3 2026): a company default, overridable per plan. Examples only.

| Rule | Example |
|---|---|
| Renewal source | Customer wallet, then AutoPay card |
| Renew when | On the expiry day, N hours before expiry at the carrier |
| Reminders | 3 days and 1 day before; on renewal; on failure |
| Grace | N days after expiry: line still works? (carrier-dependent) |
| Suspend / hotline | After grace: hotline (calls to care only) |
| Deactivate | N days after suspend; number kept for N days |
| Reactivate | Allowed within N days; fee; same number |
| Balances at renewal | **Per plan, following the carrier's rules** (owner, Dec 3 2026): reset or carry over, as the carrier plan works |
| Low-balance / data alerts | At 80 % and 100 % data used |

## 6. Retail price

| Field | Meaning |
|---|---|
| Price | Per period, in cents; effective from / to (history kept) |
| Tax display | A **setting**: prices shown plus tax, or tax included (owner, Dec 3 2026) |
| Family / multi-line price | **Base price + price per extra line**, max lines (as Telgoo5's family config), plus discounts by number of lines **and** by plan (owner, Dec 3 2026): a table of plan × line count → discount |
| AutoPay discount | Optional discount when the line renews by AutoPay, by payment type (card / bank) |
| Promotional price | Temporary price with dates (e.g. first month) |
| Channel price | **The same in every channel** (stores and online) (owner, Dec 3 2026) |
| Activation / port-in fees | If any |

## 7. Wholesale cost rules

| Field | Meaning |
|---|---|
| Per carrier mapping | Carrier plan cost + feature costs = monthly wholesale cost on that carrier |
| One-off costs | Activation, port-in, SIM / eSIM, number change fees per carrier |
| Usage costs | Overage, data top-up cost (MB), international rates |
| Effective dates | Cost history, so reports for past months use past costs |
| Margin | Retail (after discounts, before tax) − wholesale − dealer commission (from the portal) = margin per line, per plan, per carrier |
| Reconciliation | The carrier's invoice is checked against these costs line by line |

## 8. Taxes

| Field | Meaning |
|---|---|
| Tax product code | The tax service's code for the service (prepaid wireless, data-only, IoT…), per plan and per add-on |
| Taxed on | The customer's service / E911 address (ZIP+4 where possible) |
| Fees | Regulatory and E911 fees the tax service returns (some states charge prepaid wireless E911 at the point of sale) |
| Where tax is collected | Depends on the sales channel, but **telecom taxes are always calculated and collected by the BSS** (owner, Dec 3 2026): the portal and the other channels ask the BSS for the quote, including tax, and the BSS records it |
| Exemptions | Business / government customers with an exemption certificate |
| Records | Tax per charge on the receipt and in the tax report |
| Service | Not chosen yet: compare Avalara, CCH SureTax, Vertex, CereTax. **Telgoo5 calculates EcoMobile's taxes with SureTax
today** (on the service ZIP), so CCH SureTax would keep results consistent |
| Tax flags | Price includes tax or not; regulatory fee applies or not (per plan, as in Telgoo5) |

## 8a. Charges and quotes

Every money movement on a customer has a **charge type**: new sign-up, plan, renewal, plan change, extend, upgrade,
top-up, data, international (ILD), add-on, equipment, fee, refund, adjustment. Before charging, the BSS makes a **quote**
(price, discounts, coupon, tax, fees: what Telgoo5's payment_details does) that the dealer or customer sees; the charge
then uses exactly that quote.

## 9. Tables (technical)

`plans`, `plan_versions`, `plan_carrier_mappings`, `plan_mapping_features`, `plan_lifecycle_rules`, `plan_prices`,
`plan_discounts` (plan × line count), `plan_promotions`, `plan_wholesale_costs`, `plan_tax_settings`,
`plan_change_rules`, `plan_addons`. Money in cents; every table with effective dates keeps history.

## 10. Staff pages

1. **Plans**: list (status, carriers, price, active lines), plan page with tabs: details, carriers, lifecycle, prices
   and discounts, costs and margin, taxes, history.
2. **Carrier plans**: per carrier, their catalog with sync, "unconfirmed" new plans, costs.
3. **Mapping check**: plans whose carrier plan is retired or whose allowances differ.
4. **Price change**: new version with a date, four-eyes approval, preview of affected lines.

## 11. The portal today and the move

Today the portal holds `ecomobile_plans` (→ `t5_plan_code` → `telgoo5_plans`) and `catalogs` / `catalog_plans`
(dealer cost). **Agreed (owner, Dec 3 2026)**: the BSS becomes the source of plans; the portal keeps catalogs and dealer cost and
reads plans from the BSS API; Telgoo5 plan codes become the mapping rows for lines still handled by Telgoo5.

## 11a. Ideas from another prepaid BSS (reviewed Dec 4 2026, demo account, read-only)

A competing prepaid back office ("Maven") sets plans up in tabs: Basics · Carrier mapping · Pricing · Allowances · Tax ·
Availability · Lifecycle, with Price history · State prices · Wholesale prices · History on the plan page, and the
actions Retire · Clone · Publish to carrier. Compared with this scope:

| Their idea | In our scope already | Adopt (proposed) |
|---|---|---|
| Internal name / code, name customers see, badge, description, display order, max lines | Yes | — |
| Plan type (talk-text-data, data only, talk & text, other), service type (prepaid / postpaid) | Kind | Add **service type** |
| **Groups** (regular, visitor, talk & text, verification), listed apart on websites, sent as `group` in the API | No | **Yes** |
| "Billed by" a **billing partner** (the partner prices, taxes and bills; plan costs $0 here, only its customers) | No | **No** (owner, Dec 4 2026: no billing partners) |
| Carrier mapping: carrier, plan code (SOC), **billing code**, our cost, notes; at least one before activation; **Publish to carrier** with status | Mapping, wholesale cost | Add **billing code** and **publish status** |
| Price never edited: a new price row from now or a chosen date; history | Versions, price history | — |
| **Activation fee**, **SIM / kit fee**; first-line price, each extra line | Family base + per line | Add the two **fees** |
| **State prices**: same plan, another price in some states, with dates | No | **Yes** |
| Allowances incl. **"after high-speed" speed** (e.g. 128 kbps), hotspot, international, **roaming** | Most | Add throttle speed and roaming |
| Cycle: **number of days or calendar month** | Period | — |
| Tax: included / added on top; tax lines per plan; global **tax rules** (rate or amount, federal / state, products, dates) | Tax service, tax flags | **Yes, as a fallback** (owner, Dec 4 2026): manual tax rules are used when the tax service cannot answer |
| Sold in **states**; **sales channels** (CSR, dealer, API, website, app, IVR, self-care); **shown in activation wizard**; eSIM / physical / **BYOD only**; **roles that may sell it** | Channels, SIM types | Add states, wizard flag, BYOD-only, roles |
| Lifecycle: auto-renew allowed, AutoPay allowed, grace days, status during grace (active / suspended), after grace (suspended / deactivated), notifications | Yes (settings) | Add the two **allowed** switches |
| **Fallback plan**: where a line goes when it cannot renew on this plan | No | **Yes** |
| **Most cycles per customer** (e.g. 2 for a visitor plan, counted per phone number) | No | **Yes** |
| **Clone** a plan; **Retire** | Retire | Add clone |
| **ZIP service area**: a ZIP must be on before activation there | No | **Yes** (service area list) |
| Add-ons: data top-up / feature, price, validity (until plan expiry / N days), which plans | Add-ons | — |
| Promo codes: on plan price or activation fee, uses limit, states, automatic, end date | Coupons | — |

## 12. Decisions (owner, Dec 3 2026)

Plan and price changes: immediate or at the next renewal, chosen each time; an immediate change gives no credit back ·
tax display is a setting (plus tax / tax included) · telecom taxes are calculated and collected by the BSS, whatever the
channel · balances at renewal follow the plan and the carrier · lifecycle values are settings · prices are the same in
every channel · **the BSS is the source of plans**; the portal reads plans from the BSS and keeps catalogs and dealer
cost.
