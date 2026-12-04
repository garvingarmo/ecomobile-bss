# PWG CDR files (for wholesale optimization)

Source: PWG "Wholesale Partner CDR File Specification" v1.3 (Sep 26 2023) and PWG's sample sheet (Feb 2024), shared by
the owner Dec 4 2026. Staff-only document.

## Delivery
- PWG's charging system writes usage files to the partner's **FTP site every 10 minutes** (no file when there is no
  usage); the BSS pulls them. A file is written as `.tmp` and renamed to `.csv` when complete: only `.csv` is read.
- Name: `FrequencyType_VENDORID_SequenceNumber_DateTime.csv`, e.g. `DAILY_108_1_20200101000157.csv`.
  FrequencyType `daily` or `monthly`; DateTime `YYYYMMDDHHMISS` Eastern time; sequence 1 to 2,000,000,000.
- **Monthly** files hold all usage the month's invoice is built from. PWG: do not reconcile daily against monthly
  (business rules and mid-cycle rate changes differ). Daily files are archived 60 days in `/archive` (compressed).
- Retransmission is manual (ask PWG).

## Rows
- No header or trailer; comma-separated; each record ends with `;` and a newline; no commas inside fields; null fields
  empty or `NULL`.
- 36 columns A to AJ, then `BILLING_CODE` (added Sep 2023, last). New fields are always added at the end.

| Col | Field | Used for |
|---|---|---|
| A | ID | duplicate check (with the file) |
| D, E | RESOURCE_TYPE, RESOURCE | the line (MSISDN) |
| G | USAGE_TYPE | VOICE_MO, VOICE_MT, VOICE_CF, VM_DP, SMS_MO, SMS_MT, DATA |
| I | ORIGINATING_NETWORK_TYPE | HOME, NATIONAL_ROAMING, INTERNATIONAL_ROAMING |
| Q | EFFECTIVE_DATE | `YYYY-MM-DD HH:MI:SS` |
| S | UOM | SECOND, EVENT, BYTE, MBYTE, MONETARY |
| T, U | UNITS, BILLABLE_UNITS | raw and billed units (use billed) |
| AB | CHARGED_PRICE | |
| AC | GL_CODE | `R` = voicemail charge reversal (negative) |
| AE | CALL_TYPE | FREE / CHARGED |
| AG | DESTINATION_CLASS | DOMESTIC / INTERNATIONAL |
| AH | PLAN_CODE | PWG plan (e.g. 511) |
| AJ | THREEGPP_RAT_TYPE | 2G, 3G, LTE, WLAN |
| (last) | BILLING_CODE | the line's billing code on that day |

## Rounding seen in the sample
- Voice is billed per started minute: 31 s → 60 s, 91 s → 120 s.
- Plans with **shared buckets** round data up to 1 MB per session (UOM `MBYTE`: 25,794 bytes → 1 MB). Separate buckets
  bill bytes. Pool averages must use BILLABLE_UNITS, not UNITS.

## Units for pooled billing codes
MB/MOU service units = billed voice minutes (SECOND / 60) + billed data MB. SMS is unlimited on the pooled codes.
- Counted as MOU (owner, Dec 4 2026): outgoing (VOICE_MO), **incoming (VOICE_MT)**, **call forward (VOICE_CF)**.
  Voicemail counts **only when it is checked** (the subscriber's call to voicemail); a voicemail deposit (VM_DP) does not.
- To confirm with PWG: MB = 1,000,000 or 1,048,576 bytes for BYTE rows.

## Access
Telgoo5 receives PWG's CDRs today (owner, Dec 4 2026). The owner is asking PWG for the BSS's own FTP access. The FTP
login goes only into the server's `.env` (tools/env-set.php), never into chat, code or git.

## PWG MDN snapshot report (owner, Dec 4 2026)
PWG's portal export of every line (`mdn_snapshot_report_<YYYYMMDDHHMISS>.csv`, header row, 33 columns). It holds
customer names and addresses: it is never committed to git or kept outside the server.

- Columns used by the optimization: `Telephone No 1` (MDN), `Line Status` (ACTIVE, RESTRICTED, DEACTIVATED),
  `Plan Code`, `ESN/SIM`, `Current Plan Start Date`, `Current Plan Expiry Date`, `Voice Balance`, `SMS Balance`,
  `Data Balance`, `Last Usage Date(VOICE/DATA/TEXT)`, **`PWG Cost Plan`** (the line's billing code).
- Values may end with an apostrophe (spreadsheet text marker, e.g. `G01POOL500'`): strip it.
- Balances: voice in **seconds** (20,000 min = 1,200,000), SMS in events, data in **bytes**: 30,000 MB =
  31,457,280,000, so **1 MB = 1,048,576 bytes**.
- **Usage in the current plan cycle = the plan's starting bucket minus the balance** (owner, Dec 4 2026), for voice,
  SMS and data. Starting buckets per plan: 511 and 512: 30,000 MB, 20,000 min, 20,000 SMS (see the plan file).
  The snapshot covers only the current cycle of each line (cycles start on different days): scale by days into the
  cycle. CDRs remain the source for billed units (rounding, pooled MB).

**Reading the plan code in reconciliation** (owner, Dec 4 2026):
- **888** (Suspend Plan): a **non-paying** customer (no revenue). In the BSS: a line `suspended` for non-payment.
- **999** (STARTER PLAN): a line that was **activated but never paid**. In the BSS: `pending_payment`. A 999 line that
  stays unpaid is a candidate to give up on (as the portal's give-up: no top-up came).
- Any other plan: a paying line on that plan. A customer's own suspension (lost / stolen) keeps the line's plan
  (hotline only, decision 41), so it is not visible in the plan code.
- The reconciliation lists every line whose PWG plan does not match the BSS (e.g. 888 in PWG but active in the BSS, or a
  BSS line waiting for payment that PWG shows on its plan), and every 888 / 999 line that is not in the BSS
  (today's Telgoo5 lines).

Snapshot of Dec 4 2026 (counts only): 3,775 lines, 1,971 active, 28 restricted, 1,776 deactivated. Live lines by code:
G01POOL500 1,890; G02POOL750 67; G03POOL3000 12; G04POOL5000 6; G05POOL10000 6; M04SUSPEND 6; and `G03POOL300` (8) and
`G05POOL100` (3), which are **`G03POOL3000` and `G05POOL10000`** (owner, Dec 4 2026): the snapshot cuts some codes
short. An import of the snapshot maps a code that is the start of exactly one known code to that code, and lists it. Plan 511 lines: 1,880 on G01POOL500. On 511, scaled to 30 days:
about 126 minutes and 385 texts a month on average, and almost no data (3 of 1,885 live lines used 1 MB or more this
cycle): about 126 units a line against the 500-unit cap.
