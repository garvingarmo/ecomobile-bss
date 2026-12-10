# Telgoo5 behind the BSS: the bridge design (owner decisions, Dec 8 2026)

Staff-only (Telgoo5 is confidential; never named to dealers or customers).

## Layout

Front ends (dealer portal, My Account, activation pages) → **EcoMobile BSS** → carriers directly (PWG, later Telispire,
APEX) **or Telgoo5**, per customer. The front ends only ever call the BSS API; they never call Telgoo5 or a carrier.
This avoids building two paths in every front end.

## Decisions

1. **All customers in the BSS.** Every Telgoo5 customer and line is loaded into the BSS and marked **managed by
   Telgoo5** until it is switched over. Telgoo5 keeps running those customers (renewals from its wallet, its own
   automations).
2. **Initial load by manual upload** of Telgoo5's exports (owner): all existing data, old data included. Every export is
   kept as-is in Telgoo5 archive tables (staff-only, read-only, searchable after Telgoo5 is switched off); live customers
   are mapped from the archive into BSS accounts and lines (matched to PWG's MDN snapshot by number and SIM; families
   as families). Files are never committed.
3. **New activations go through Telgoo5 first** (owner): new customers are created through Telgoo5 and marked managed by
   Telgoo5, as today, until a switch sends new activations straight to the carrier (BSS-managed).
4. **Telgoo5 wins** when the BSS and Telgoo5 disagree about a Telgoo5-managed customer (owner): the BSS shows the
   difference and staff update the BSS from Telgoo5 with one click; the BSS never pushes its values into Telgoo5.
5. **Actions pass through.** A top-up, plan change, port fix, Wi-Fi Calling change, etc. on a Telgoo5-managed customer is
   sent by the BSS to Telgoo5 (which reaches the carrier) and recorded in the BSS only after Telgoo5 confirms. Both stay
   in sync.
6. **Sync.** On opening a Telgoo5-managed customer, the BSS looks the customer up in Telgoo5 (customer_info, line_inquiry)
   and prompts if anything differs; a nightly comparison reports differences; every pass-through action refreshes the
   record. Staff should stop changing customers directly in Telgoo5's own portal once the bridge is live.
7. **Switch-over per customer** (and in batches, with undo): the BSS takes the plan expiry as it is, the Telgoo5 wallet
   balance moves into the BSS wallet (debit in Telgoo5, credit in the BSS), and Telgoo5 stops managing the account
   without touching the carrier (change_account_status "not electronically": to confirm with Telgoo5 first). From then
   the BSS runs the customer (renewals from the BSS wallet, direct carrier calls).

## Rules for Telgoo5-managed customers in the BSS

- The BSS expiry / renewal job skips them (Telgoo5 renews); the BSS never renews or suspends them by itself.
- All Telgoo5 calls go through one queue, one at a time (single-use tokens), no fixed pauses.
- The owner's standing activation rules apply as in the dealer portal (top up the line itself, Dispatched / Active /
  Suspend before a top-up, never push to Active, Wi-Fi Calling OFF then ON, give-up order: debit, Inactive, refund).
- The dealer portal's Telgoo5 client and quirks (docs/telgoo5-migration-inventory.md) are reused for the BSS's Telgoo5
  connection.

## Build order

1. Telgoo5 archive tables and the upload page (dry run, load, reload safely), shaped on the real export files.
2. Mapping into BSS accounts and lines (managed by Telgoo5), reconciliation report against the PWG snapshot.
3. The BSS's Telgoo5 connection (Integrations page, token queue, lookup first, then pass-through actions).
4. Routing by "managed by" in every BSS action and in the API; out-of-sync prompt; nightly comparison.
5. Switch-over (per customer, batch, undo).

### Built (Dec 8 2026)

- **Telgoo5 connection** (`App\Telgoo5\Client`): Settings > Integrations > Telgoo5 (Vendor ID, Username, Password, PIN
  encrypted; Agent ID, API user ID = token_id, address, timeout; Bridge on / off; Test = log-in only). The portal's
  request format: agent_id, token_id, source API on every call; single-use tokens (the next one from each answer, kept
  10 s); **one call at a time** (a lock; the next call goes as soon as the previous one answered); 20-digit ICCIDs kept as
  text; every call in supplier_calls (supplier telgoo5), names, addresses, PINs and passwords masked, token never kept.
- **Managed by**: `customers.managed_by` / `lines.managed_by` (`bss` or `telgoo5`), `t5_enrollment_id`, `t5_customer_id`.
  The upload (step 1-2) sets them. A Telgoo5 line is never renewed or suspended by the BSS's expiry job, and the BSS's own
  carrier actions (top-up, suspend, Wi-Fi Calling) refuse it: changes go through Telgoo5.
- **BSS API through Telgoo5** (`App\Telgoo5\Bridge`, docs/api-v1.md "Customers still on the earlier system"), for a
  Telgoo5-run line or a number not in the BSS yet, when the bridge is on:
  line lookup (customer_info with the family), top-up (add_wallet CASH; Dispatched / Active / Suspend only; first top-up
  to the line itself, a family member's renewal to the main line; Telgoo5's transaction ID made from the caller's
  reference, so a retry never charges twice), eSIM QR (e_sim_details, every look logged), port-in fix (update_portin)
  and cancel (cancel_port). No internal names in the answers.
- **Telgoo5 wins**: each lookup compares status, paid through, SIM and IMEI with the BSS line and keeps the differences
  (`lines.t5_diff`); the customer page compares on opening (at most every 10 minutes), shows "out of step with Telgoo5",
  and an admin takes Telgoo5's values with one click (line event `synced`). Telgoo5 is never changed by a sync.
- Tests: tests/Feature/Telgoo5/Telgoo5BridgeTest.php (a fake Telgoo5 with single-use tokens, families, statuses).

- **New activations through Telgoo5** (Dec 9 2026, `App\Telgoo5\Activation`), copied from the portal's
  OrderService / LineWatch. On when: the bridge is on, "New activations through Telgoo5" is on (Integrations > Telgoo5),
  and the carrier's "New lines created by" is Telgoo5 (Carriers page; PWG and BlueConnects by default). The API, staff
  orders, queue and statuses are unchanged; only how lines are created differs.
  1. Checks in Telgoo5 before anything is created: SIM (get_inventory_sim_detail: this network, Free), IMEI
     (get_query_device / check_device_compatibility: blacklisted refused; an eSIM line needs eSIM confirmed), port
     (validate_portin), plan offered in the state (the plan's **Telgoo5 plan code** on the Plans page → plan_id from
     plan_list for the state, kept 6 h), email present.
  2. check_service_availability: the account's enrollment (line 1 of a new account); one per other line; Add a Line uses
     the account's enrollment as parent (API `account` = an EM account, or a phone number / enrollment of an Active
     Telgoo5 account).
  3. One create_prepaid_postpaid_customer_v2, parent_enrollment_id also inside each line; answers matched by enrollment.
     No answer: lines "checking" with the SIM held; the order watch finishes them if created, else fails them after
     activation.noanswer_minutes (SIM freed).
  4. First top-up on the line itself (add_wallet CASH, the plan's price) only when Dispatched / Active (read at once, then
     every 2 s for ~8 s; otherwise the watch sends it); at most once (a no-answer counts as sent and is flagged).
  5. Wi-Fi Calling OFF then ON with the 911 address (not wanted: OFF); 6. the number once Telgoo5 starts the line;
     eSIM without ICCID: assign_esim (≤3, hourly); 7. ports: query_portin every 15 min; complete → top-up → active.
  The customer and lines are kept in the BSS as run by Telgoo5; money stays in Telgoo5 (not the BSS wallet). A line not
  finished after activation.watch_give_up_hours is flagged Urgent for staff, never given up by itself (the owner's
  give-up order: debit, Inactive, refund, is not automated here).

### Next

- Give up on a line through Telgoo5 (XML DR debit, change_account_status Inactive) as a staff action.
- Plan change and reconnect of a lapsed line through Telgoo5 (change_plan, change_account_status); Wi-Fi Calling.
- Nightly comparison report.

Waiting for: Telgoo5's export files (customers / enrollments, lines, wallet balance and history, payments and
transactions, autopay, port-ins, notes, SIM / eSIM inventory).

## Request limit (owner, Dec 9 2026)

Telgoo5 raises an alarm above 50 requests a minute **per endpoint and action** (e.g. `/customer` `customer_info`; the
log-in counts as its own). Every request the BSS sends (pages, the API, commands) goes through
`App\Telgoo5\Client::pace($path, $action)`: it waits until fewer than `services.telgoo5.per_minute` (Settings >
Integrations > Telgoo5, default 45, never above 50) of the same endpoint + action were sent in the last 60 seconds. `telgoo5:refresh`
keeps its own slower pace (`--per-minute=30` by default) so staff pages and the dealer portal keep room.

## Which route a new line takes (owner, Dec 10 2026)

- **The plan decides**: Plans > Edit details > *Activate through*: **Through Telgoo5** (needs the Telgoo5 plan code) or
  **Directly with the carrier** (needs a carrier plan linked). Existing plans started as Telgoo5 when they had a Telgoo5
  code. Through Telgoo5 also needs New activations through Telgoo5 on and the carrier's Telgoo5 code.
- **Which screens offer a plan** is the plan's *Sold in* channels: **CSR** = the BSS activation screens (New activation,
  Add a line; the direct form on a customer's page lists the CSR plans activated directly with the carrier), Dealer portal,
  My Account, and so on.
