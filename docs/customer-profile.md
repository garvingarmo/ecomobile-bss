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
