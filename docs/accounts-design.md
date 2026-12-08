# Customer accounts: design (owner decisions Dec 8 2026)

The BSS replaces Telgoo5 as the system of record for customers. This is the structure every line, payment, renewal and
notice hangs on. Status: design agreed; build in three steps (below).

## Concepts (owner's definitions)

- **Account.** One account holder pays for everything on the account: one account number, PINs, contacts, addresses,
  payment methods and **one account wallet**.
- **Multi-line account.** An account with several lines, on any carriers (e.g. a T-Mobile line through PWG and a Verizon
  line through Telispire), paid by one account holder. Each line is separate: its own plan, balance at the carrier,
  number and renewal date.
- **Family plan.** Lines that **share features and balances**. At PWG: a parent line with child lines (PWG API 3.33
  AddNewLine / 3.34 RemoveLine). Every plan on the parent (service and top-up plans) is shared with its children;
  children cannot use their own plans while they are children; roles cannot be swapped without removing the lines first.
  The parent must be on a plan made for shared use. (PWG's wholesale pool billing codes, e.g. M03POOL…, are not
  family sharing.)
- **Multi-line discount.** A benefit of either: separate lines (multi-line) or family members get a lower price once the
  account (or the family) reaches a set number of lines (plan line discounts, already in the BSS).

## Structure

| Part | Holds |
|---|---|
| Account (today's `customers`) | account number (EM…), status (pending, active, suspended, closed), type (individual, business; business name), account PIN and port-out PIN (encrypted), selling dealer and store (for commissions), language, autopay on/off and the card it uses (how autopay charges is the company-wide setting, not per account), wallet balance |
| Contacts | account holder and authorized users: name, phone, email, role, notice preferences (SMS / email opt-in) |
| Addresses | service (default 911 address), billing (cards), shipping (SIMs); each in USPS form |
| Lines | belong to one account, any carrier; own plan, number, SIM, status, renewal date (paid through) |
| Family groups | parent line + child lines on one account and one carrier; the family plan is on the parent; one renewal date for the family |
| Wallet ledger | every credit (top-up, payment, PIN, refund, adjustment) and debit (renewal, plan change, fee, refund out) on the account, with amount, balance after, reference (idempotent), line, who, channel (staff, portal, My Account, autopay), and for payments the gateway transaction |
| Payment methods | cards saved at a payment gateway: gateway (Payflow Pro today; Stripe as an option), the gateway's token / reference, brand, last 4, expiry, billing ZIP. **Never card numbers** in the BSS |
| Payment gateways | one Integrations page each (keys encrypted, Test button); charges, refunds and autopay go through the card's own gateway |

## Rules

**Money in.** Every payment (portal top-up by amount, staff payment, PIN, autopay charge, My Account) goes into the
account wallet as a credit. Partial or extra amounts simply stay as balance.

**Renewal** (each separate line on its own date; a family once, on the parent's date):
1. The renewal amount is the line's (or family's) plan price for its state, with the multi-line / family discount and
   taxes.
2. The wallet holds enough → debit the wallet, renew at the carrier (PWG Purchase), new paid-through date.
3. Not enough and autopay is off → the line (or the whole family) is suspended for non-payment (decision 33 flow:
   suspend plan, hotline; customer keeps the plan; a payment brings it back).
4. Autopay is on → **Settings → Billing → Autopay charges**: one company-wide setting in the BSS settings, never per
   customer (owner, Dec 8 2026: both options; starts with the first):
   - **only when the wallet is short** (default): charge the card on file for the missing amount, credit the wallet,
     then renew from the wallet;
   - **every renewal**: charge the card the full renewal amount, credit the wallet, renew; any wallet balance stays.
   A declined charge → suspended as in 3, and the customer is told (notices workstream).

**Family plan.**
- Adding a member: same account, same carrier, the parent on a sharing plan → PWG AddNewLine. The child's own plan
  stops renewing while it is a child.
- Removing a member: PWG RemoveLine. The line then needs its own plan (bought from the wallet) or it is suspended.
- Non-payment of the parent's renewal → the family is suspended together.
- Price by number of members.

**Activation and Add a Line** top up the line itself (owner's standing rule): the order's payment is credited to the
account wallet and the new line's first period is debited at once. Renewals then follow the rules above.

**Moving customers from Telgoo5.** Each Telgoo5 customer (matched to PWG by MDN and SIM) becomes one account; Telgoo5
family parents and children become family groups (or separate lines on one account, where they do not share); the
Telgoo5 wallet balance becomes the opening wallet credit; autopay customers keep autopay when their Payflow reference
can be matched (docs/telgoo5-migration-inventory.md).

## Build steps

1. ✅ Dec 8 2026 **Accounts:** account fields, contacts, addresses, wallet ledger, payments into the wallet (staff and API, by amount),
   renewals from the wallet (separate lines), multi-line discount on renewals; existing BSS customers carried over with
   nothing lost. API: top-up by amount, account and lines lookup.
2. **Family plans:** family groups, PWG AddNewLine / RemoveLine, family renewal on the parent, member pricing.
3. **Payment gateways and autopay:** gateway layer (Payflow Pro first, Stripe ready), saved cards (tokens only),
   autopay with the setting above, declines, refunds.
