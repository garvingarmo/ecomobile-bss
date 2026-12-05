# AT&T APEX: checklist for the onboarding call

Staff-only. Started Dec 5 2026 from AT&T's 12 OpenAPI specs and the AT&T DevEx pages (study: `docs/apex-api.md`).
APEX (AT&T Partner Exchange) is a separate carrier from BlueConnects; dealers and customers only see "AT&T". Tick each
item and write AT&T's answer under it. Items already answered by AT&T's own documents are ticked with the source.
Never write keys, secrets or passwords here.

## 1. Onboarding and access

- [x] **How do we reach the APIs?** *Answered (Getting started, step 1):* not over the open internet; AT&T sets up a
      **dedicated line or VPN** with our network team.
  - [ ] Which one for EcoMobile (site-to-site IPsec VPN?), what AT&T needs from us (public IP of our end, subnets,
        encryption settings), and how long it takes. Our server is a VPS today and moves to Google Cloud later: can the
        VPN be moved / doubled then?
  - [ ] Is there also an IP allow-list, and for which address (VPN end or NAT IP)?
- [x] **Authentication model.** *Answered (JWT Token Authentication page; all specs):* JWT bearer token from
      `https://login.microsoftonline.com/e741d71c-c6b6-47b0-803c-0f3b32b07556/oauth2/v2.0/token` (form-data
      `client_id`, `client_secret`, `grant_type=client_credentials`, `scope`), sent as `Authorization: Bearer`.
      Old `client_id` / `client_secret` header credentials do not work for tokens; new ones are issued.
  - [ ] Confirm we must **not** send `client_id` / `client_secret` headers (the page says both "continue sending where
        required" and "must not be included"; the specs show only `Authorization`).
  - [ ] One client ID / secret / scope for all the Mobility APIs, or one per API? Separate credentials for UAT and
        production? The exact `scope` (`api://<application-id>/.default`).
  - [ ] Token lifetime (one spec says about 3599 s), limits on token requests, secret expiry and rotation.
  - [ ] Who at EcoMobile receives the credentials ("authorized customer contacts") and how (stored only on the BSS
        server, never in chat, email threads or code).
  - [ ] We should never be given `userName` / `userPassword` (the old model in "Getting started"): confirm.
- [ ] **UAT access**: when, and with which test FAN / BANs, test SIMs (physical and eSIM), test IMEIs / EIDs, and test
      numbers for ports. Is UAT connected to a real test network (can a test phone make calls)?
- [ ] The **Sandbox** page in the site menu: what is it, and can we use it before the VPN is ready?
- [x] **Production URLs.** *Answered (Mobility Endpoints page)* for all APIs except CNAM.
  - [ ] The CNAM endpoint (UAT and production), and whether CNAM is part of our access.
  - [ ] Line Details: UAT is `uat-subscriber-details-eapi`, production `att-subscriber-details-eapi` (with `att-`):
        confirm the production name.
- [ ] Which APIs EcoMobile will be enabled for (all 12? Service Qualification? PDP?).
- [ ] Latest specs and a change notice for API changes (deprecations, deadlines).

## 2. Account structure (FAN / BAN)

- [ ] Is EcoMobile given **one FAN**? Can we have more (e.g. test and live)?
- [ ] **BAN model for a prepaid reseller**: one BAN (or a few) for all EcoMobile lines, or one BAN per end customer?
      `POST /billing-account` requires `businessName` and asks about tax exemption: what do we send for a consumer?
- [ ] Maximum lines per BAN; any cost or limit per BAN.
- [ ] Who is billed and taxed: EcoMobile per BAN? Tax exemption (`taxExemptionRequest`, `businessTaxId`) for resale?
- [ ] What `relatedParty.role` values exist for a BAN (example "Business Contact")?
- [ ] BAN move (TOBR): the overview mentions **contract term eligibility and early termination fees**: do any apply to
      our lines? When would we use it?
- [ ] Is there a call to list our BANs or read a BAN (other than the create / update records)?

## 3. Commercial and billing

- [ ] How are we billed: per line per month on the rate plan's `recurringCharge`, per day, by usage? Price per rate plan
      and feature code.
- [ ] Bill cycle: `account.billingCycleDate` is per BAN; can we choose it? Proration on activation, plan change and
      cancel?
- [ ] Is a **suspended** line billed? A cancelled one until when?
- [ ] Invoice: frequency and format, per-line detail (number, plan, features, days, usage) for reconciliation.
- [ ] Activation, port-in, number change, SIM / eSIM fees; minimum commitments; deposits.

## 4. Rate plans and features

- [ ] The **catalog for EcoMobile**: rate plan codes (like `APX1GNS23`, `APX0K5P20`) with data (total and high-speed),
      talk, text, hotspot, international, price, and whether eSIM / BYOD are allowed. No plan-list API exists: how do
      we get updates?
- [ ] Feature codes (SOCs) for EcoMobile, what each does, which plans need / exclude which features, and defaults at
      activation. Meaning of the example codes `APXBIILDP`, `APXGM611`, `AZIRRLHDF`, `NIRMAPEX`.
- [ ] Is **`WCAL`** the Wi-Fi Calling feature? Is it free, and does it need an address first?
- [ ] Is there a plan for suspended / unpaid lines (like a $0 or minimal plan), or a data block / hotline feature?
- [ ] Shared / pooled plans (e.g. "Mobile Share"): can several lines share data, and how?
- [ ] What happens at the end of a plan's data: throttle, block or overage? When does the allowance reset (bill cycle
      date)?
- [ ] The "equipment catalog" named on the overview page: is there an API?

## 5. Prepaid behaviour and lifecycle

- [ ] Confirm there is **no expiry or prepaid period at AT&T**: a line stays on its rate plan until we change, suspend
      or cancel it, and EcoMobile keeps the prepaid period, renewals and grace itself.
- [ ] Can usage allowances be reset on our date (the customer's renewal) instead of the bill cycle?
- [ ] Rate plan change: immediate when `effectiveDate` is empty? Allowed in the middle of a cycle? Proration? How
      many changes per cycle?
- [x] **Reactivation window.** *Answered (Mobility APIs overview):* Restore a cancelled subscriber "if cancelled
      within 60 days".
  - [ ] Same number on Restore? Fee? Does the line come back on its old plan and features?
- [ ] The full list of `subscriberStatus` values and `statusReasonCode` values in Line Details (examples `A`, `EE`).
      Cancelled = `C`?
- [ ] After how long does a cancelled number go back to AT&T's pool?

## 6. Suspend, resume, cancel

- [x] **What status changes exist.** *Answered (Status Change spec and overview):* `mode` `S` Suspend, `R` Resume,
      `C` Cancel, `M` Restore; used "for non-payment or customer request".
- [ ] The **`reasonCode` list for each mode** (only `CR` is in the spec): non-payment, customer request, lost / stolen,
      fraud, port-out, other. Which one for each of our cases?
- [ ] While suspended: can the line reach 911, customer care, a payment number? Is there a **hotline** (redirect all
      calls) option?
- [ ] How long can a line stay suspended before AT&T cancels it?
- [ ] Can a line be cancelled directly from Suspended?
- [ ] `effectiveDate`: future dates allowed? Can a future-dated change be withdrawn?
- [ ] Can a suspended line have its plan changed (to a cheaper plan while unpaid)?

## 7. Activation

- [ ] Typical time from `POST /service-activation` to `Success`; the longest. All values of
      `serviceActivation.status`.
- [ ] Is `ratePlanCode` required in practice (not marked required in the spec)?
- [ ] Is `imei` required? `technologyType` values (5G devices: still `LTE`?).
- [ ] `serviceZipCode`: does it pick the area code? Can we choose a number (the `subscriberNumber` "known reserved
      number"): how do we reserve one?
- [ ] `relatedParty`: is the subscriber's address used for E911, tax, or only records? Street fields required in
      practice?
- [ ] The list of CSI fault messages / codes on `Error`, and which mean "fix and resend" vs "never".
- [ ] **SIM check before activation**: is there any way to check a SIM is valid, ours and unused (no SIM status API in
      the specs)?
- [ ] **SIM files**: format, columns, delivery for new physical SIM batches.
- [ ] Device compatibility check by IMEI (no API in the specs)? Locked / blacklisted devices? The overview says device
      change "enforces any device restrictions": which?
- [ ] Coverage check by ZIP / address for mobile (Service Qualification is for fiber / Internet Air only?).

## 8. eSIM

- [ ] With `sim: "esim"`: does AT&T **push the profile to the EID**? Is the EID required in practice?
- [ ] Can we get a **QR code / activation code** (SM-DP+ address + matching ID) for customers who activate before having
      the phone, or for a phone whose EID we do not know?
- [ ] How do we learn the eSIM's ICCID after activation (Line Details `BLDeviceInfo.SIM`?) and its download status?
- [ ] `resend-ota-profile` needs an 18–20 digit SIM: does it work for eSIM (re-download), and what does it fix?
- [ ] eSIM to physical SIM and back via `device-change`: supported? Limits?

## 9. Port-in

- [ ] **How a port-in becomes an active line**: `create-port` has no SIM or rate plan. Do we call `service-activation`
      with `subscriberNumber` = the porting number? Before or after the port completes? Temporary number meanwhile?
- [ ] `businessName` is required on create-port: what do we send for a consumer (our name?).
- [ ] `portDirection` values `A`, `C`, `D`: meanings.
- [ ] Old carrier account numbers with letters: `oldServiceProvider.billingAccountNumber` only allows digits
      (`^\d{6,}$`).
- [ ] The values of `portRequestStatus`, `portRequestLineStatus` and `statusReasonCode`, and the rejection codes with
      their meaning. Usual time to complete. Polling frequency allowed.
- [ ] `update-port`: must the whole body be resent? How many updates are allowed?
- [ ] Cancel reasons other than `CC`.

## 10. Port-out

- [ ] How a port-out from an EcoMobile line is validated: against the **BAN and the BAN password**? With one shared BAN
      that would let anyone who knows them port any EcoMobile number: can each line (or customer) have its own
      transfer PIN? Can we see or set it by API?
- [ ] How are we told a number has left (notification? Line Details status / reason?), and when.
- [ ] Is a port-out authorised by AT&T alone, or can we be asked to validate?

## 11. E911 and Wi-Fi Calling

- [ ] Which address does AT&T use for **E911 on Wi-Fi Calling**: the "primary place of use" (`ppuAddress`,
      `update-contact-info`), the activation `relatedParty` address, or one the customer enters on the phone?
- [ ] Is there an address validation step (no API in the specs)? What happens with an address AT&T cannot validate?
- [ ] Is Wi-Fi Calling on by default with certain plans, or always a feature (`WCAL`) we add?
- [ ] VoLTE / HD Voice: any feature needed?

## 12. Requests, status and notifications

- [ ] **Callbacks / webhooks**: can AT&T notify us when an activation, status change, plan change, port, BAN move or
      device change finishes, and of port-outs and device changes made by the customer? Format and signing.
- [ ] Until then, the polling interval AT&T expects for the GET-by-ID calls, and how long records are kept.
- [ ] All status values (`Submitted`, `Pending`, `Success`, `Error`, others?); is case guaranteed (`Success` vs
      `SUCCESS`)?
- [ ] Device change: always finished in the answer (`Success`), or can it be `Submitted`?
- [ ] PDP provisioning returns the batch ID only inside `message`: is there a field?

## 13. Technical

- [ ] **Rate limits** per API / per client / per second; the HTTP code when exceeded (no `429` is documented).
- [x] **HTTP status codes.** *Answered (HTTP Status Code page):* 200, 401, 404, 406, 415, 500, 501, 503 (the specs add
      400, 403, 405).
  - [ ] After a `500` or a timeout on a change, did AT&T act? Is a repeated `x-trace-id` recognised (idempotency), or
        can we look a request up by `x-trace-id`?
  - [ ] Are `502` / `504` possible from the gateway?
- [ ] `x-trace-id` format (UUID?) and whether it must be unique per request; `x-transaction-id` (CNAM only?).
- [ ] `PATCH /update-port/{portRequestId}` lists the header `-trace-id`: a typo for `x-trace-id`?
- [ ] `GET /service-activation/{id}` lists no `x-trace-id`: send it anyway?
- [ ] Timeouts: how long can a submit take to answer?
- [ ] Maintenance windows and a status page.

## 14. Usage, CDRs and reconciliation

- [ ] **Usage and balances per line** (data, voice, SMS): no API in the specs. Is there one, or a portal / report?
- [ ] **CDR / usage files**: format, delivery (SFTP?), frequency, sample file.
- [ ] Wholesale invoice per BAN with per-line detail; sample.
- [ ] Subscriber List paging (`page_size`, `current_page` headers): maximum page size, how to know the last page; does
      it list cancelled lines?

## 15. Other services

- [ ] **CNAM**: where does the `ocn` come from, and is caller-name display included for our lines?
- [ ] Voicemail reset: what is reset (password, greetings, mailbox)? Can the customer set a new password after?
- [ ] Number change: fees, limits per line, and whether vanity numbers cost extra.
- [ ] SMS to a line, network refresh / cancel location: any API?

## 16. Support and operations

- [ ] Support contact and hours; how to open a ticket (quote our `x-trace-id` and AT&T's `transactionId`).
- [ ] A staff portal for EcoMobile to look up lines and ports.
- [ ] Escalation for port-outs and fraud.
