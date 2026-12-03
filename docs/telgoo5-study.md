# Telgoo5 study: what EcoMobile's current BSS does, and what the BSS takes from it

Dec 3 2026. Source: Telgoo5's REST API reference (`docs/telgoo5-api-reference.md` in the dealer portal repository,
from apidocs.telgoo5.com) and Telgoo5 behaviour confirmed by the portal's tests (portal `CLAUDE.md`). Staff-only:
Telgoo5 is confidential.

## 1. How Telgoo5's API works

- One base URL (`https://www.vcareapi.com:8080`), a few endpoints (`/customer`, `/plan`, `/payment`, `/topup`, `/wallet`,
  `/autopay`, `/features`, `/pin`, `/coupon`, `/inventory`, …); the operation is the `action` field.
- Every call: `token` header from `authenticate`, `agent_id` (the API user), `source` (API, WEBSITE, DEALER_PORTAL, CSR).
- **Tokens are single-use** (portal experience): calls can never run in parallel.
- `external_transaction_id` is echoed back (our reference); no idempotency promise.
- Success and failure both come back with HTTP 200: `msg_code` RESTAPI000 = success, RESTAPI110 = error with `errors[]`,
  RESTAPI001 = token expired / already used.
- The customer's line is identified by **enrollment_id** (one per line; the parent's for an account).

## 2. What Telgoo5 offers (functions)

| Area | Calls | Notes |
|---|---|---|
| Sign-up | check_service_availability (ZIP → enrollment_id), plan_list (per ZIP), payment_details, make_payment (card / Stripe hosted / dealer wallet), create_prepaid_postpaid_customer_v2 (single or multi-line, port-in), validate_portin, cancel_portin, refund_payment | Order: availability → plans → price → payment → customer |
| Numbers | new_number_activation_with_zip_code, mdn_change, get_area_code | |
| Porting | submit_portin, create_portin_v2, query_portin, update_portin, cancel_portin | |
| Customer | customer_info, update_information, change_address, verify_contact_detail, check_duplicate_customer, update_external_account_number, add_notes, customer_login / change_password | `customer_info`: plan, expiry, wallet, eSIM QR (`e_sim_details`), disconnection info |
| Line | line_inquiry (carrier's live status, balances in KB), change_account_status, assign_esim, remove_line | |
| Status | change_account_status: Active / Inactive / Suspend / Restore / Cancel, **electronically or not** (carrier told or only Telgoo5), with a disconnection reason ID | Reconnecting a lapsed line (Active, electronically) starts a free plan period (portal finding) |
| Plans | plan_list, **Change / Renew Plan** (pay + change in one call), change_plan (after a separate payment) | See section 3 |
| Pricing | payment_details: price, discounts, coupon, **taxes (calculated by SureTax on the service ZIP)**, regulatory fees, activation fee, per `payment_type` | Charge types: NEW_SIGNUP, PLAN, CHANGE_PLAN, RENEW_PLAN, EXTEND_PLAN, UPGRADE, TOPUP, ILDTOPUP, DATA, EQUIPMENT_PURCHASE |
| Top-ups | topup_list (types TOPUP, DATA, ILD, ADDON, IRTOPUP, per state), add_topup (one or several lines) | |
| Wallet | add_wallet (cash, card, other) | Accepts money on inactive accounts (REST); the older XML ADDWALLET does not. XML `DR` debits by MDN |
| Payments | make_payment, refund_payment, get_invoices (paid / unpaid), estimated_charges (next bill), repayment_schedule, early_device_installment_payment | |
| AutoPay | set_autopay (card / e-check, months, alert threshold, card check), check_autopay (next date), cancel_autopay; saved cards (add / list / update / remove) | Card numbers pass through the API |
| Features | change_feature (Wi-Fi Calling with E911 address), network_reset, vm_reset | **To change the E911 address: feature off, then on** (why the portal sends WFC OFF then ON) |
| Devices / SIM | check_device_compatibility, check_esn_status, device_swap, sim_swap, get_inventory_sim_detail, equipment_list | |
| Usage | get_usage (last 90 days, details or summary) | |
| Dealer | dealer wallet add / balance, sales_info | |
| PINs | validate_pin, redeem_pin (by MDN) | Recharge / plan PINs |
| Coupons | coupon validate (fixed / percent, dates, which products) | |
| Other | insurance, shipping methods, refer a friend, security questions, Lifeline / ACP enrolment | Lifeline not used by EcoMobile |

## 3. Plan renewal and plan change

**One call does both: "Change / Renew Plan"** (`POST /plan`, `action: change_plan`):

| Field | Values | Meaning |
|---|---|---|
| `change_plan_type` | `RENEW_PLAN` / `CHANGE_PLAN` | Renew the same plan, or switch to another |
| `change_type` | `IMMEDIATE` / `ONEXPIRY` | Now, or **stacked**: the new plan starts when the current one expires |
| `keep_original_expiry` | `Y` / `N` | Immediate change: keep today's expiry date, or start a fresh period (30 days or the plan's length) from today |
| `no_of_months` | 1, 3, … | **Buy several periods in advance** (current + next months) |
| `payment_method` | CREDIT_CARD, WALLET, CASH, DEALER_WALLET, OTHER_PAYMENT_OPTION (e.g. Stripe hosted) | Money taken in the same call; or paid first with make_payment and passed as `is_payment_completed=Y` + transaction / invoice numbers |
| `enrollment_ids` | list | Multi-line: **one call per line** for different plans; renewals of a family go to the **parent** line |

Behaviour seen in the portal (tests):
- RENEW_PLAN / CHANGE_PLAN, IMMEDIATE, WALLET, keep_original_expiry N **takes the money** from the customer wallet; the new
  plan **shows after a short delay**.
- It does **not lift a suspension**: a suspended line needs a status change too.
- A top-up / plan only goes to an account that is Dispatched, Active or Suspend.
- A lapsed (Inactive) line: wallet credit works (REST add_wallet), then Active (electronically) reconnects it.

**Plan record** (fields of plan_list, kept in the portal's `telgoo5_plans`):
plan_id / plan_code, plan_name, carrier, plan_state (per state), talk / text / data (+ unlimited flags, data = total MB),
plan_price / total_plan_price, is_tax_included, is_regulatory_fee_applicable + regulatory_fee_charge_details,
**plan_expiry_days / plan_expiry_type**, **grace_period_allowed_days**, **advance_billing_month / advance_purchase_discount /
advance_repayment_month(_allowed)**, **autopay_discount (card) / prepaid_ach_autopay_discount**, **is_familyplan +
familyPlanConfig (base_amount, line_amount, extra_line_cal_type, max_line)**, multiline_planconfig, is_connected_plan /
connected_plans, is_byod, allowed_device_type, offer_type, plan_discount_details, display_* (name, price, data, minutes,
text, description, sequence, status), enrollment_type, Plan_service_type.
Missing from plan_list: plan status (live / old) and plan type (kept by the portal from an old download).

## 4. What the BSS takes from Telgoo5

| Telgoo5 idea | In the BSS |
|---|---|
| Renew and change in one operation with `IMMEDIATE` / `ONEXPIRY` | Plan change: **immediate or at next renewal** (owner's rule); "at next renewal" is a **scheduled plan** on the line, applied by the renewal engine |
| `keep_original_expiry` | For an immediate change: keep the paid-until date, or start a new period today (and credit or not: owner question) |
| `no_of_months` / advance purchase discount | **Buy N periods ahead**, with an optional discount per plan |
| Grace days per plan | Lifecycle rule per plan (already in the scope) |
| Family config: base amount + amount per extra line + max lines | Family / multi-line pricing: **base price + per-line price**, max lines, plus our discount table |
| AutoPay discount (card / ACH) | Plan field: AutoPay discount by payment type |
| Charge types (NEW_SIGNUP, RENEW_PLAN, CHANGE_PLAN, TOPUP, DATA, ILD, EQUIPMENT…) | The BSS's charge types on the customer ledger and receipts |
| payment_details = price + discounts + coupon + tax + fees, before paying | A **quote** step before every charge (shown to dealer / customer), then the charge |
| Taxes through **SureTax** on the service ZIP | CCH SureTax is the tax service EcoMobile's taxes already run through: strongest candidate (continuity) |
| Regulatory fee flag / tax-included flag per plan | Plan tax settings |
| Top-up types incl. ILD, add-ons, international roaming | Add-on and top-up kinds |
| Status change electronically or not | Every status change says whether the carrier is told; reasons from a list |
| PIN validate / redeem by phone number | Same two operations for PIN vouchers |
| Connected plans | Plan bundles (e.g. a plan that brings an add-on) |

## 5. What the BSS does differently

| Telgoo5 | BSS |
|---|---|
| Single-use tokens, no parallel calls | Signed requests per call; parallel up to each carrier's rate limit; order kept per line |
| HTTP 200 for errors, no idempotency | Stored request with our ID; never resent blindly; queue when the carrier is down |
| Card numbers sent through the API | Card data never reaches the BSS: gateway tokens / hosted fields only (PCI) |
| Plan shows "after a short delay"; status differs from the carrier's | The BSS keeps its own line state and checks the carrier after each change |
| Plan change does not lift a suspension | Renewal = one order: take money → renew at carrier → restore if suspended → confirm |
| plan_list returns old and non-live plans without status | Plan status and versions are the BSS's own (`docs/plan-structure.md`) |
| Fixed set of flows | Our own rules, per plan and per carrier |
