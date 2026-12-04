# Users, roles, groups and security: scope

Started Dec 3 2026 with the owner. Covers who can use the BSS, what each person may do, and the security rules around
it. Staff-only document. Status: **proposal**; items marked *(owner)* need a decision.

## 1. Who uses the BSS

| Who | How they reach the BSS | Signs in to the BSS? |
|---|---|---|
| **EcoMobile staff** (care, finance, inventory, management, IT) | Staff site `bss.ecomobile.com` | Yes: staff accounts (this document) |
| **Dealers / master agents** | Through the dealer portal | No: the portal calls the BSS with its channel key; the portal keeps dealer accounts and roles |
| **Customers** | Through My Account and self-activation | No: those sites call the BSS with their channel keys; customer sign-in stays there |
| **Systems** (portal, My Account, self-activation, later partners) | BSS API | Channel keys (signed requests), not people |
| **TSPs** (prepaid distributors, phase 2) | **PIN files** e-mailed by EcoMobile; **RTR** (real-time recharge) through a partner API (owner, Dec 3 2026) | **No**: a partner API key per TSP, limited to top-ups / recharges |
| **Aggregators** (notifications to us) | Webhook endpoint | No: signed / allow-listed callbacks |

So "users" in the BSS are **EcoMobile staff**: in-house and **outsourced** teams (owner, Dec 3 2026). Everyone else comes through a
channel that has its own sign-in.

## 2. The building blocks

```
Permission  = one action ("sims.codes.view", "wallet.refund", "pins.generate")      → defined in code
Role        = a named set of permissions ("Customer care", "Finance")               → managed on a staff page
Group       = a team of people ("Care team Miami", "Warehouse")                     → managed on a staff page
User        = a staff member: belongs to groups, gets the roles of its groups (+ any direct role)
Limits      = numbers attached to a role (max refund, max wallet credit per day)
```

- **Permissions are fixed in code** (the list below grows with each module). Nobody can invent a permission on a page.
- **Roles are bundles of permissions**, editable by an admin, with default roles shipped (section 4).
- **Groups are teams.** A user gets the roles of every group they belong to; one person can be in several groups.
  Groups are also used to route tickets, to report per team, and to switch a whole team on or off.
- **A user's access = union of their groups' roles + roles given directly** (direct roles for exceptions only;
  shown in red on the user's page so they are reviewed).
- **Scope by brand or region**: left out (owner, Dec 3 2026). Every staff member with a permission sees all of
  EcoMobile's data for it.

## 3. Permissions by module

Grouped as they will appear on the role editor. `view` = read; `manage` = change; ⚠ = sensitive (reason required,
recorded); ⚠⚠ = needs a second person to approve (four-eyes).

| Module | Permissions |
|---|---|
| Home / health | `health.view` |
| SIM lookup | `sims.lookup` |
| SIM codes | `sims.codes.view` ⚠ |
| Inventory | `inventory.view`, `inventory.import`, `inventory.change_status` (void / restock) ⚠, `inventory.export` ⚠ |
| SIM assignment (phase 2) | `inventory.assign` |
| Aggregator call log | `calls.view`, `calls.full_answer` ⚠ |
| Customers / CRM | `customers.view`, `customers.edit`, `customers.view_unmasked` ⚠ (full address, date of birth…), `customers.export` ⚠⚠ |
| Lines | `lines.view`, `lines.suspend_restore` ⚠, `lines.deactivate` ⚠, `lines.change_sim_imei` ⚠, `lines.change_number` ⚠, `lines.reset_voicemail` |
| Orders / activation | `orders.view`, `orders.activate`, `orders.retry`, `orders.give_up` ⚠ |
| Porting | `ports.view`, `ports.manage`, `ports.portout_pin` ⚠ |
| Wallet / billing | `wallet.view`, `wallet.credit` ⚠ (within limit), `wallet.debit` ⚠, `wallet.refund` ⚠ (within limit; above it ⚠⚠), `payments.view`, `payments.refund` ⚠⚠ |
| Plans / catalog | `plans.view`, `plans.manage` ⚠⚠ (prices), `plans.supplier_codes` |
| Coupons / promotions | `coupons.view`, `coupons.manage` ⚠ |
| PIN vouchers (phase 2) | `pins.view`, `pins.generate` ⚠⚠, `pins.export` ⚠⚠, `pins.disable` ⚠, `pins.assign_tsp` |
| Tax | `tax.view`, `tax.manage` ⚠⚠ |
| Tickets (phase 2) | `tickets.view`, `tickets.manage`, `tickets.assign` |
| Notifications | `notifications.view`, `notifications.templates` ⚠ |
| Reports | `reports.operations`, `reports.finance`, `reports.export` ⚠ |
| Reconciliation | `reconcile.view`, `reconcile.manage` |
| Settings / integrations | `settings.view`, `settings.manage` ⚠⚠, `integrations.manage` ⚠⚠ (keys stay in Secret Manager) |
| Users / roles / groups | `users.view`, `users.manage` ⚠, `roles.manage` ⚠⚠, `groups.manage` ⚠, `access_log.view` |
| API channels | `channels.manage` ⚠⚠ |
| Audit | `audit.view` |

## 4. Default roles (proposal)

| Role | For | Main permissions |
|---|---|---|
| **Owner** | The owner (1–2 people) | Everything, including approving four-eyes actions and role changes. Cannot be removed by an Admin. |
| **Admin** | Platform administrator | Everything except approving their own four-eyes actions; cannot grant Owner |
| **Operations manager** | Runs daily operations | All views; lines, orders, ports, inventory changes; approves care actions above limits |
| **Customer care** (tier 1) | Front-line care | Customers, lines, orders view; reset voicemail; SIM lookup; SIM codes ⚠; wallet credit up to a small limit; tickets |
| **Customer care senior** (tier 2) | Escalations | Tier 1 + suspend / restore, change SIM / IMEI, port management, refunds up to a limit |
| **Finance** | Money and reconciliation | Wallet / payments view, refunds ⚠⚠, finance reports, reconciliation, tax view |
| **Inventory / warehouse** | SIM stock and shipping | Inventory view / import / change status, SIM assignment, shipments |
| **Porting specialist** *(owner: needed?)* | Port desk | Ports view / manage, lines view |
| **Read-only / auditor** | Accountant, auditor, investor | All views, masked; no codes, no full answers, no exports |
| **IT / developer** | Technical support | Health, call log (masked), settings view; **no customer data unmasked, no codes** |

Today's three roles map as: `admin` → Admin, `csr` → Customer care, `inventory` → Inventory / warehouse.

## 5. Groups (proposal)

Start with one group per team, e.g. **Management**, **Customer care**, **Finance**, **Inventory / warehouse**, **IT**.
Each group carries its default role. Groups are also used for: ticket queues, team reports, and switching a team off at
once.

EcoMobile has **in-house and outsourced teams** (owner, Dec 3 2026). Each group is marked **in-house** or
**outsourced**; proposed defaults for outsourced groups: masked data only, no exports, no full answers, optional IP
restriction to the provider's office, and their own accounts (never shared logins). *(owner: team names.)*

## 6. Security rules

**Sign-in**
- Password + two-factor (authenticator app) for every staff account (**in place**). **Remember this computer**
  (owner, Dec 4 2026): after a correct code a computer can be trusted for **90 days** (back-office setting Settings → Security; 0 switches it
  off); the
  password is still needed there, the code is not. Each remembered computer is kept (hashed) on the server and is
  forgotten on password change, two-factor reset, account switched off, or with "Forget my computers". **Staff accounts need only a
  valid email** (owner, Dec 4 2026): any domain, in-house or outsourced, the same password + two-factor for all. No
  Microsoft sign-in (SSO) planned; when someone leaves, their BSS account is switched off by hand.
- Passwords: at least 12 characters, mixed case and a number (**in place**); checked against known-leaked passwords
  (to add); temporary passwords must be changed at first sign-in (**in place**).
- Wrong attempts slowed down per email and IP (**in place**); after 10 in a row the account locks for 15 minutes and
  an admin is notified (to add).
- Sessions: secure cookies (**in place**), signed out after **30 minutes idle** and **12 hours** at most (to set);
  "sign out everywhere" on password change and when an account is switched off.
- Sign-in from **anywhere with two-factor**, plus an **optional IP restriction per user or per group** (e.g. an
  outsourced team only from its provider's office) (owner, Dec 3 2026).
- Email to the user on each new sign-in from a new device / IP (to add).

**Doing things**
- Least privilege: a new person gets the smallest role that fits; extra access is time-limited if possible.
- ⚠ actions ask **why** and are recorded (**in place** for SIM codes and full answers).
- ⚠⚠ actions need a **second person** (four-eyes): the request waits until someone with the permission approves;
  nobody approves their own request. The list is agreed (owner, Dec 3 2026): price changes, refunds above the limit,
  PIN generation and export, settings, role changes (and the other ⚠⚠ items above).
- **Money limits** per role (wallet credit and refund per action and per day): agreed (owner, Dec 3 2026); amounts set on
  the Roles page.
- Masking by default: identifiers and personal data are masked unless the role has `*.view_unmasked`.
- Exports are recorded (who, what, how many rows) and limited by role.
- CPNI: customer-specific information is given to a caller only after the account PIN / security check; care screens
  show whether the caller was verified.

**Records**
- **Audit log** of every change (who, what, before / after, when, from which IP), append-only, never edited; kept **as
  long as possible** (owner, Dec 3 2026): no automatic deletion; revisit when it grows.
- **Sensitive-access log** (**in place**): every look at codes, full answers, unmasked data, exports.
- Monthly **access review**: the owner gets a list of users, their roles, last sign-in, unused accounts. Accounts unused
  for 60 days are switched off automatically (owner, Dec 4 2026; **in place**, Settings → Security).
- Joiner / mover / leaver: accounts created only by Admin / Owner; switching a person off removes all sessions at once.

**Break-glass**
- One sealed Owner account, used only if all admins are locked out; its use alerts the owner.

**Systems**
- API channel keys: one per system, signed requests (**in place**); scopes per channel (the portal may activate, My
  Account may not; a **TSP may only recharge**); rotation every 12 months and at once if exposed.
- **TSP PIN files** are e-mailed by EcoMobile (owner, Dec 3 2026). A PIN file is money: sent as an **encrypted file**
  (password-protected archive) with the password sent another way (phone / SMS), each export recorded and needing a
  second approval; later option, SFTP.
- Aggregator and gateway keys only in the server's `.env` / Secret Manager, never shown on a page.

## 7. Staff pages to build

1. **Users**: list, create (temporary password delivered by email or shown once), switch off / on, reset two-factor,
   groups and direct roles, last sign-in, sign out everywhere.
2. **Groups**: members, roles.
3. **Roles**: permissions grouped by module (tick boxes), limits, who has it.
4. **Approvals**: four-eyes requests waiting, approve / refuse with a note.
5. **Audit log** and **Access log**: search and filter.
6. **My account**: password, two-factor, my sessions.

## 8. How it is built (technical)

- Tables: `permissions` (seeded from code), `roles`, `role_permission`, `groups`, `group_role`, `group_user`,
  `user_role` (direct), `role_limits`, `approvals`, `audit_log`, plus the existing `sensitive_access_log`.
- Checks in code: `can('wallet.refund')` on every action and page; a page hides what the role may not do, and the
  server refuses it anyway.
- The well-known Laravel package `spatie/laravel-permission` covers roles and permissions; groups, limits, approvals
  and the audit log are added around it.

## 9. Phases

| Phase | What |
|---|---|
| **Now (next build)** | Permissions in code; roles, groups, users pages; audit log; idle / max session times; lockout; sign-out everywhere. Today's 3 roles become database roles. |
| **With billing** | Money limits, four-eyes approvals, masking by role, export records. |
| **Later** | IP allow-list, scopes per brand / region, partner (TSP) accounts, monthly access review email. |

## 10. Answered by the owner (Dec 3 2026)

In-house and outsourced teams · email on Exchange Online (Microsoft 365) · sign-in from anywhere with two-factor, optional
IP restriction per user or group · four-eyes list agreed · money limits for care agreed · no scope by brand / region ·
audit log kept as long as possible · TSPs: PIN files e-mailed, RTR through a partner API (no TSP sign-in).

## 11. Open questions

1. **Team names** (and which are outsourced), to create the groups.
2. ~~Microsoft sign-in (SSO)~~: answered Dec 4 2026: no; staff accounts need only a valid email.
3. ~~Unused accounts~~: answered Dec 4 2026: yes, after 60 days (in place).
4. **Money limit amounts** for each care role.
