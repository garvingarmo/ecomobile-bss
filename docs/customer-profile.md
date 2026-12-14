# Customer profile

Owner's list (Dec 9 2026), built in steps. Staff open it from Customers (one search box for every customer, BSS or Telgoo5; Customer lookup was merged into it, /lookup still forwards there).

## Step 1 (this release)

- **Caller verification first** (as Maven's CPNI gate). Until the caller is verified, staff see only the name, account
  number, status and the lines' numbers, plans and expiry. Ways: the account PIN the caller gives (5 wrong PINs = 15
  minutes locked, every wrong one logged), photo ID in person, or "without verifying" with a reason (logged). It lasts
  30 minutes per staff member (`caller_verifications`), and can be ended.
- **Tabs**: Overview, Lines, Billing, Notes, History, Access.
  - Overview: customer information (name, date of birth, email, phone, physical/911 and mailing address), account and
    IDs (EcoMobile account number and enrollment IDs, NetIP account ID, Run by Telgoo5, Telgoo5 account number and
    enrollment ID until Telgoo5 is retired, activation date), notification settings (transactional / marketing, email /
    SMS), PINs (shown with a reason, logged), authorized users, addresses (mailing, billing, shipping).
  - Lines: each line's MDN, SIM, IMEI, make/model, eSIM, carrier, ported MDN, account type, plan, price, expiry, grace,
    billing code, enrollment IDs, NetIP account ID; **Live status** (the carrier's line inquiry; for Telgoo5 lines, as the dealer portal's Line Status: customer_info by number finds the enrollment ID when the line has none, kept, then Telgoo5's line_inquiry
    for lines it runs); eSIM QR and **Send QR to customer** (email, QR image inside, logged); features now on the line.
  - Billing: the wallet. Notes: add (type, line, pinned), void (never deleted). History: line events, wallet and notes
    together. Access: verifications and every PIN / eSIM look.
- Line enrollment ID: EN + 7 digits from the row number, given to every line (existing lines in the migration).

## Next steps

2. Line functions: SIM / eSIM swap (second approval), MDN change, device swap, plan renew / change, top-ups, feature
   changes, HLR query, voicemail reset, cancel network, port in an existing number, multiline upgrade / remove.
3. Billing: invoices, saved cards, autopay, Redeem PIN. My Account login (BSS as master).
4. Loyalty, discounts, affiliation codes, tickets, notifications sent.

## One profile for every customer (Dec 9 2026)

Customers still run by Telgoo5 have a BSS copy of their account and lines, flagged `managed_by = telgoo5`
(`App\Telgoo5\Mirror`). Search, profile, notes, history and caller verification are the same for everyone; the
**line actions** (top up, give a top-up, Wi-Fi Calling, MDN change, SIM / eSIM swap) go to Telgoo5 for a flagged line
and to the BSS for the others.

- The copy is made when staff search a Telgoo5 customer (number, SIM or enrollment ID), and will be made for everyone
  by the Telgoo5 customer file loader (current and past customers).
- Telgoo5 wins: opening the profile refreshes flagged lines from customer_info (at most every 2 minutes, up to 5 lines).
  What the BSS has no column for (Telgoo5 plan name and code, wallet, renewal price, line status, family) is kept in
  `lines.t5_data`. A Telgoo5 plan code the BSS does not sell goes on the retired placeholder plan `T5-OTHER`.
- A line the BSS runs that also exists in Telgoo5 is only compared, never overwritten.
- Family: a member line joins the account of its main line. Past customers: lines deactivated, account closed.

### Loading the Telgoo5 customer download

`php artisan telgoo5:load-customers /home/bssadmin/imports/telgoo5` (dry run; `--apply` to load; `--refresh` to also
update lines already in the BSS). Reads every `*.csv` in the folder (comma, tab or semicolon), joins the same line across
files on the enrollment ID (else the phone number; a later file only fills empty values), loads main lines before family
members, and never reads the SSN or password columns. Output is counts only. Fields the download lacks (plan expiry,
wallet, IMEI, plan code) come from Telgoo5 when the profile opens.
- Telgoo5 reuses numbers: lines are matched by enrollment ID; a line in service holds its number, a past line keeps it
  as `t5_data.former_mdn` (shown "(former)", found by search after the line in service and Telgoo5). Two lines in service
  with the same number: the second is not loaded and is listed.
- The dry run also prints the status values as Telgoo5 writes them, how full each column is, how Main MDN relates to
  the line's number, and numbers shared by several lines (counts only).
- `--examples=no-number|in-service-shared-number|unknown-status`: 10 such lines, without personal details.
- Families: Telgoo5's download does not show them (Main MDN is the line's own number). The owner knows the 4 multi-line
  accounts: `php artisan accounts:join-lines <main number> <member number>... [--apply]` moves the members onto the main
  line's account (an emptied account is closed). Refreshes from Telgoo5 keep them there.
- `--skip-never-activated`: leaves out past applications with no number, no SIM and not in service (the 2015-era
  AECN… / WEM… rows: 4,148 in batch 1). `--examples=shared-account` lists Telgoo5 Account Numbers shared by several
  lines; `--group-by-account` puts such lines on one BSS account (the first line loaded holds it; members never rename it).
- After the load: `php artisan telgoo5:refresh` (dry run: one call, prints the field names customer_info returns and
  whether a PIN is among them) then `--apply` refreshes every Telgoo5 line in service not refreshed in the last hour
  (`--all` includes past lines, `--limit=N`). One call after another, no pauses.

## Step 2: line functions (Dec 9 2026)

Customer profile > Lines > Line actions. For a line run by Telgoo5 (almost all today), through Telgoo5:

| Action | Telgoo5 call | Who |
|---|---|---|
| Top up (cash taken) | add_wallet | admin + authenticator code |
| Renew / change plan, from the wallet | change_plan (WALLET, RENEW_PLAN / CHANGE_PLAN, IMMEDIATE), plan_id from plan_list | admin |
| Give a top-up (paid / free) | add_topup | admin + code |
| Wi-Fi Calling on / off | change_feature (OFF then ON) | admin |
| Voicemail reset, network reset | vm_reset, network_reset | admin |
| Device swap | device_swap (new IMEI) | admin |
| MDN change | mdn_change | admin |
| SIM / eSIM swap | sim_swap, **after a second admin approves** (Approvals) | anyone asks; another admin approves |
| Cancel line | change_account_status Inactive, Electronically, issue_id from Integrations | admin + code |
| Port in a number (existing line) | validate_portin, then create_portin_v2_when_create_customer_was_called_without_portin_tag on the line's enrollment; query_portin / cancel_port with the ported number | CSR Manager |

A family member's plan is renewed from the main line. Suspend / restore of Telgoo5 lines stays in Telgoo5 (a restore sets
the account Active, which the BSS never does by itself). Lines on an account (CSR Manager, Lines tab > Lines on this account): move an existing line here (by its number), take
the selected line off to its own new account (holder details copied to edit) or onto another account; an emptied account
is closed. A new line is an activation (Add a line, admin). Telgoo5 has no API to join or split a family: for its lines
the family plan is also changed in Telgoo5's screens. the same functions for lines the BSS runs come with each carrier's connection.

## Roles (owner, Dec 9 2026)

| Role | Can do |
|---|---|
| CSR (`csr`) | Find customers, verify callers, notes, notification settings, Live status, eSIM QR, ask for a SIM / eSIM swap, the other pages CSR already had |
| CSR Manager (`csr_manager`) | Everything a CSR does, plus every line change (top up, renew / change plan, give a top-up, Wi-Fi Calling, resets, device swap, MDN change, suspend / restore, cancel line) and approving other people's SIM swaps (Approvals) |
| Admin (`admin`) | Everything, including settings, plans, editing accounts and IDs, activations |

`php artisan staff:create <email> --role=csr_manager --set-role` changes an existing account's role.

## Line changes for lines the BSS runs (Dec 14 2026)

Lines the BSS runs (not Telgoo5's) are changed straight at the carrier from the profile's Line actions
(`staff.lines.change`, `LineChangeController` → `LineService`). CSR Manager and admin. Each one needs the carrier
function switched on under Carriers → PWG → Functions.

| Action | Carrier function | PWG request |
|---|---|---|
| SIM / eSIM swap (asked by one, approved by another CSR Manager) | change_sim (+ sim_status for the SIM check) | SwapESN |
| Number change (new number in a ZIP's area) | change_number | SwapMDN |
| Device swap (device check, then the IMEI is kept) | device_check | QueryDevice |
| Voicemail password reset / language | voicemail | ResetVoicemailPassword / ResetVoicemailLanguage |
| Network reset / network lookup (read only) | network_tools | CancelDeviceLocation / QueryHLR |
| Cancel line (authenticator code) | deactivate | Disconnect |
| Reconnect (within the plan's number retention days; plan price + reactivation fee from the wallet) | reactivate | Reconnect |

- eSIM swap with no ICCID takes the next free eSIM of the carrier from inventory; the new QR is then under eSIM QR.
  The new SIM is reserved, marked used on success (sent to Check if the carrier refuses); the old SIM is voided.
- Reconnect: the wallet is debited first and given back if the carrier refuses.
