# Plans in one place: the BSS (owner, Dec 9 2026)

**Problem.** A plan lived in Telgoo5, the dealer portal (ecomobile_plans, catalogs, telgoo5_plans), the BSS, and possibly
My Account and the activation site; a change had to be repeated by hand (the 7 portal plans whose Telgoo5 code pointed at
another plan were found that way).

**Rule.** The BSS is the one place for plans and products: names, descriptions, allowances (talk, text, data, high speed,
after high speed, hotspot), cycle, prices (and per state), fees, taxes shown, states, channels, SIM types, line discounts,
autopay, lifecycle, carrier plans and the Telgoo5 plan code. Changed only on the BSS Plans page (every change in the plan's
history).

| App | Keeps | Reads from the BSS |
|---|---|---|
| Dealer portal | dealer catalogs and dealer cost: which dealer sells which BSS plan (by BSS plan code) at what cost | every plan detail |
| My Account, activation site | nothing | the plans of their channel |
| Telgoo5 | read-only; changes only when the owner instructs Telgoo5 | (the BSS keeps the code; Plans > Compare with Telgoo5 flags differences) |

**How the apps read plans.**
- `GET /api/v1/plans/sync` (signed, as every BSS API call): every plan (active, hidden, retired) with every shared detail,
  `version` and an `ETag`. The app keeps its own short-lived copy (for speed) and asks every few minutes with
  `If-None-Match: <ETag>`: 304 when nothing changed.
- **Resync from BSS button** in each app (owner, Dec 9 2026): asks without If-None-Match and replaces the copy at once;
  shows when it last synced and the version.
- `GET /api/v1/plans?channel=&state=&network=&sim=` stays for "what can be sold here now".
- Later: the BSS notifies the apps when a plan changes (webhook), so the copy refreshes at once.

**Steps.**
1. ✅ BSS (Dec 9 2026): `/plans/sync` with ETag; plans sold through Telgoo5 listed (they have no direct carrier plan);
   Plans > Compare with Telgoo5 (Telgoo5's plan_list for a state against the BSS: missing code, not offered in the
   state, price or data differs).
2. Dealer portal: catalogs point to BSS plan codes; plan pages show BSS data; its plan editor read-only for shared
   details (link to the BSS Plans page); the sync job and the Resync button.
3. My Account and the activation site: plans from the BSS (sync + Resync button).
4. Retire the portal's copies of plan details once every app reads the BSS.
