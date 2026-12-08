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

Waiting for: Telgoo5's export files (customers / enrollments, lines, wallet balance and history, payments and
transactions, autopay, port-ins, notes, SIM / eSIM inventory).
