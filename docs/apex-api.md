# AT&T APEX: API study

Staff-only. Written Dec 5 2026. Nothing here has been tried against AT&T yet: every statement comes from AT&T's
documents, and anything they do not say is marked as a question (collected in `docs/apex-checklist.md`).

**Sources**

- **Specs**: the 12 OpenAPI 3 files the owner received from AT&T (listed in 1.2).
- **Pages**: AT&T's developer site ("AT&T DevEx", section "APEX APIs"), sent by the owner as PDFs: *Getting started with
  Mobility*, *Mobility APIs overview*, *JWT Token Authentication*, *Mobility Endpoints*, *HTTP Status Code*, *FAQ*.
  The site's menu also lists a *Sandbox* page and a *Service Qualification API* that we do not have.

Where the pages and the specs disagree, section 9 lists it.

**Name rule.** APEX is a new, separate carrier for the BSS on the AT&T network. It has nothing to do with BlueConnects
(another AT&T aggregator already listed). Dealers and customers only ever see the network **"AT&T"**; the word "APEX"
stays on staff pages, in code and in these documents. Proposed carrier code: `apex` (to confirm by the owner).

## 1. Summary

### 1.1 What APEX is

- **APEX = AT&T Partner Exchange.** The overview page: "AT&T Partner Exchange Distributors and Solution Providers are
  now offered the opportunity to integrate their proprietary sales infrastructure with AT&T via the Mobility APIs",
  for line configuration, line details, service activation, billing accounts, "looking up the equipment catalog"
  (no API for it is listed), port management and number change.
- **Private network access only** (Getting started, step 1): the Mobility APIs "are not available through an open
  internet connection"; AT&T "will work with your network team to provide **dedicated line or VPN access**". So a VPN
  from the BSS server to AT&T is needed before the first call, which affects the hosting plan (VPS now, Google Cloud
  later: Cloud VPN / NAT).
- AT&T Mobility's own APIs for **"solution providers"** (every spec says so). The service names end in `-eapi`
  (`att-service-activation-eapi`, `att-status-change-eapi`, ...) and sit on AT&T's API gateway (`*.gw.cloud.att.com`,
  UAT on `*.nprd-gw.cloud.att.com`).
- The account model is **AT&T business (postpaid) accounts**: a **foundation account (FAN, 8 digits)** holds one or more
  **billing accounts (BAN, 12 digits)**, and each line (**subscriber number**, 10 digits) sits on a BAN. Creating a BAN
  needs a `businessName` and can carry a business tax ID. Examples in the specs are business products ("MOBILE SHARE
  DEVICE", "INTL DAY PASS BUS", "Internet Air for Business").
- There is **no prepaid concept** anywhere: no balance, wallet, top-up, plan purchase, expiry or usage. A line stays on
  its **rate plan code** (with optional **feature codes**) until it is changed, suspended or cancelled. AT&T bills the
  BAN on a cycle (`account.billingCycleDate` in Line Details).
- Most changes are **asynchronous**: the call answers with a record ID and a status (`Submitted` / `Pending`), and a
  GET by that ID gives the result. There are **no callbacks or webhooks** in the specs.
- Activation errors come back as a "`<CSI fault description>`" (CSI is AT&T's back-end layer): the specs give no
  error-code list.

### 1.2 The 12 APIs

| # | File (spec title, version) | Endpoints | Purpose |
|---|---|---|---|
| 1 | Service-Activation (`att-service-activation-eapi` v1.1) | `POST /service-activation`, `GET /service-activation/{id}` | Activate a new line on a BAN with a rate plan, features, SIM or eSIM. Async. |
| 2 | Subscriber-List (`att-subscriber-list-eapi` v1.1) | `POST /subscriber-list` | List lines by FAN, BAN, subscriber number or status (A / S), paged. |
| 3 | Line-Detail (`att-subscriber-details-eapi` v1.01) | `POST /linedetails-subscriber-number`, `POST /linedetails-sim`, `POST /linedetails-imei` | One line's status, plan, features, device, SIM, IMSI, APN / PDP, BAN and bill-cycle date. |
| 4 | Rate-Plan-Change (`att-rate-plan-change-eapi` v1.1) | `PATCH /rate-plan-change`, `GET /rate-plan-change/{id}` | Change the rate plan and / or add / remove feature codes. Async. |
| 5 | Status-Change (`att-status-change-eapi` v1.1) | `PATCH /status-change`, `GET /status-change/{id}` | Suspend, resume, cancel, restore a line. Async. |
| 6 | Port-Management (`att-port-mgmt-eapi` v1.1) | `POST /port-eligibility`, `POST /create-port`, `PATCH /update-port/{portRequestId}`, `PATCH /cancel-port/{portRequestId}`, `GET /inquire-port/{portRequestId}` | Port-in only (eligibility, create, update, cancel, status). |
| 7 | Number-Change (`att-number-change-eapi` v1.1) | `POST /number-change/show/npaNxx`, `POST /number-change/change/npaNxx`, `POST /number-change/show/npaNxxLine`, `POST /number-change/change/npaNxxLine`, `POST /number-change/change/zipcode`, `GET /number-change/show/{id}` | Give a line a new number: by ZIP, chosen NPA-NXX, or a chosen number (pattern). |
| 8 | Line-Configuration (`att-line-config-eapi` v1.1) | `PATCH /line-config/device-change`, `GET /line-config/device-change/{id}`, `PATCH /line-config/ban-move`, `GET /line-config/ban-move/{id}`, `PATCH /line-config/update-contact-info`, `POST /line-config/resend-ota-profile`, `POST /line-config/reset-voicemail` | Device / SIM change, move a line to another BAN, contact name and address, resend OTA profile, reset voicemail. |
| 9 | Line-Config-Update--Contact ("Line Configuration - Update Contact Information API" 1.1) | `PATCH /line-config/update-contact-info` | The same operation as in #8, as its own spec with stricter field rules (see 5.9). |
| 10 | Billing-Account (`att-billing-acct-mgmt-eapi` v1.1) | `POST /billing-account`, `PATCH /billing-account`, `GET /billing-account/addAccount/{id}`, `GET /billing-account/updateAccount/{recordId}` | Create and update a BAN under a FAN (business name, contact, address, tax exemption, account password). |
| 11 | APEX-CNAM ("CNAM - Caller ID API" 1.1) | `POST /cnam`, `PATCH /cnam` | Read and set the caller ID name (CNAM) of up to 100 numbers. |
| 12 | PDP-Provisioning (`att-pdp-provisioning-eapi` v1.1) | `POST /ip-request`, `POST /provisioning-request`, `GET /status-request/{batch-id}`, `POST /cancellation-request` | Static IP and custom APN on a line's data profile, up to 10 lines a request (IoT / business data). |

## 2. Connection

### 2.1 Authentication

- **OAuth 2.0 client credentials** (scheme `oauth2ClientCredentials` in every spec). Token URL (the same in all 12 specs,
  Microsoft Entra ID):
  `https://login.microsoftonline.com/e741d71c-c6b6-47b0-803c-0f3b32b07556/oauth2/v2.0/token`
- The **client ID, client secret and scope** are "provided separately to authorized customer contacts through the
  customer onboarding process". The scope appears in the specs only as `<scope>` / `<scope-value-provided-during-onboarding>`.
  Whether one scope covers all 12 APIs is not said (question).
- The token is a **JWT** sent as `Authorization: Bearer <token>` on every call. Line-Config-Update--Contact says tokens
  are valid for "approximately **3599 seconds**". The BSS should cache the token (Redis) and fetch a new one shortly
  before it expires, never log it, and fetch once more on a `401`.
- Token request (JWT Token Authentication page): `POST` to the token URL with **form-data** fields `client_id`,
  `client_secret`, `grant_type` (`client_credentials`) and `scope`, all mandatory. The page's sample scope has the
  form `api://<application-id>/.default`. The answer's `access_token` goes in `Authorization: Bearer <access_token>`.

**Authentication models on AT&T's pages (old and new)**

| Model | Source | How | Status |
|---|---|---|---|
| Client ID headers | Getting started, step 2 | "you will be provided with `userName` and `userPassword` security credentials", sent as headers `client_id: ...` and `client_secret: ...` on every request | **Old.** The JWT page: "The client ID and client secret authentication method has been sunset and must no longer be used." |
| JWT bearer token | JWT Token Authentication page; all 12 specs | Get a token from the Microsoft token URL with a client ID / secret **issued for the token flow** ("existing client ID and client secret credentials ... will not work for JWT token generation. Partners will be required to obtain a new client ID and client secret"), then `Authorization: Bearer` on every call | **Current.** Applies "to all partners who consume our APIs", i.e. all the Mobility APIs. |

The JWT page contradicts itself on the old headers: "this change does not eliminate the use of client ID and client
secret in API requests where they are currently required ... Continue sending the client ID and client secret in the
API request where required", but its closing "Important Note" says they "must not be included in any API request".
The specs list only `Authorization` (no `client_id` / `client_secret` headers) on every operation. **Plan: Bearer token
only, no credential headers**, and ask AT&T to confirm (checklist). New EcoMobile credentials are for the token flow
from the start, so the old `userName` / `userPassword` should never be needed.

Token lifetime: about 3599 seconds (Line-Config-Update--Contact spec); the pages give none.

**Credentials** go only into the BSS server's `.env` (Google Secret Manager after the move to Google Cloud), never in
chat, code, git or logs. Proposed names:

| Name | Secret? | Holds |
|---|---|---|
| `SUPPLIER_APEX_CLIENT_ID` | yes | OAuth client ID |
| `SUPPLIER_APEX_CLIENT_SECRET` | yes | OAuth client secret |
| `SUPPLIER_APEX_SCOPE` | treat as secret | The scope given at onboarding |
| `SUPPLIER_APEX_ENV` | no | `uat` or `live`: picks the base URLs below |
| `SUPPLIER_APEX_FAN` | no (account number) | EcoMobile's foundation account number, if AT&T gives one FAN |

The token URL and base URLs are not secret: they belong in `config/suppliers.php` / the carrier record.

### 2.2 Headers

| Header | Where | Notes |
|---|---|---|
| `Authorization: Bearer <token>` | every operation | required |
| `x-trace-id` | every operation except `GET /service-activation/{id}` (only `Authorization` listed there) | required. "Trace ID passed between API hops for end-to-end traceability". Billing-Account and Line-Configuration give it `format: uuid`. **Proposal:** send the BSS request's own transaction ID (a UUID) as `x-trace-id` on every call, the GET included, and keep it in the log. |
| `-trace-id` | `PATCH /update-port/{portRequestId}` | a typo in the spec (the leading `x` is missing); send `x-trace-id` and confirm. |
| `x-transaction-id` | CNAM only, optional | "Traceable ID used to uniquely identify transactions". |
| `content-type: application/json` | listed as required by CNAM; implied everywhere (JSON bodies; `415` is documented) | send on every call with a body. |
| `page_size`, `current_page` | `POST /subscriber-list` only, optional, strings | paging is in **headers**, not the body. |

### 2.3 Base URLs (exact)

From the *Mobility Endpoints* page, which matches the specs wherever both give a URL and fills the specs' gaps
(marked "page only"):

| API | UAT | Production |
|---|---|---|
| Subscriber List | `https://uat-att-subscriber-list-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-subscriber-list-eapi.gw.cloud.att.com/api/v1` (page only) |
| Service Activation | `https://uat-att-service-activation-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-service-activation-eapi.gw.cloud.att.com/api/v1` |
| Port Management | `https://uat-att-port-mgmt-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-port-mgmt-eapi.gw.cloud.att.com/api/v1` |
| Billing Account | `https://uat-att-billing-acct-mgmt-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-billing-acct-mgmt-eapi.gw.cloud.att.com/api/v1` |
| Status Change | `https://uat-att-status-change-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-status-change-eapi.gw.cloud.att.com/api/v1` |
| Number Change | `https://uat-att-number-change-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-number-change-eapi.gw.cloud.att.com/api/v1` |
| Line Configuration (incl. Update Contact) | `https://uat-att-line-config-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-line-config-eapi.gw.cloud.att.com/api/v1` |
| Rate Plan Change | `https://uat-att-rate-plan-change-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-rate-plan-change-eapi.gw.cloud.att.com/api/v1` |
| Line Details | `https://uat-subscriber-details-eapi.nprd-gw.cloud.att.com/api/v1` (no `att-` in UAT) | `https://att-subscriber-details-eapi.gw.cloud.att.com/api/v1` (page only; `att-` in production) |
| PDP Provisioning | `https://uat-att-pdp-provisioning-eapi.nprd-gw.cloud.att.com/api/v1` | `https://att-pdp-provisioning-eapi.gw.cloud.att.com/api/v1` (page only) |
| Service Qualification (no spec) | `https://uat-att-servicequal-eapi.nprd-gw.cloud.att.com/api/v1/service-qualification` | `https://att-servicequal-eapi.gw.cloud.att.com/api/v1/service-qualification` |
| CNAM | **not on the page or in the spec** (the spec says to ask AT&T's API services team) | **not given** |

Each API has its own host; the paths in this document are relative to that host's `/api/v1`. The Service
Qualification URLs include the resource path. Per the FAQ, Service Qualification checks an **address** for AT&T
business fiber / Internet Air (fields `fiberOnSiteIndicator`, `serviceQualificationAdditionalProperties`,
`ABFIntervalDetails.abfQualificationStatus` "LG", `IntervalDetails.fiberFastQualType` "ONNET",
`IntervalDetails.maxSpeed`, `IntervalDetails.interval` = build-out days): it is **not mobile coverage**, and its
answer `id` is what activation's `serviceQualification` (AIA-B plans only) refers to. Not needed for phones. The 403 example in
Service Activation shows a host `att-service-activation-eapi.nprd-gw.cloud.att.com` (without `uat-`): an inconsistency
in the example only.

### 2.4 Format and errors

- JSON over HTTPS; methods POST, PATCH, GET. Lookups that take identifiers (Line Detail, Subscriber List, NPA-NXX lists)
  are **POST** with a JSON body, not GET.
- **Error body** (`StandardError`, all specs), every field required:
  `node` (API name, e.g. `att-service-activation-eapi`), `code` (number, the HTTP code), `message` (e.g. `Forbidden`),
  `description` (detail), `transactionId` (AT&T's, a UUID), `traceId` (echoes the trace), `time` (UTC, e.g.
  `2024-03-12T01:23:45.678Z`).
- HTTP codes: the specs document `400`, `401`, `403`, `404`, `415`, `500`, `501`, `503` on every API and `405`, `406`
  on most. AT&T's *HTTP Status Code* page lists only `200` OK, `401` Unauthorized ("Invalid credentials to access the
  API"), `404` Resource Not Found, `406` Not Acceptable, `415` Unsupported Media Type, `500` Internal Server Error,
  `501` Not Implemented, `503` Service Unavailable ("temporarily unable to handle the request"). Neither has **`429`**
  (rate limit) or the gateway codes `502` / `504` (questions).

**How the BSS treats each answer** (proposal, from the page and the specs; the BSS rule "never blindly retry a
state-changing call" applies):

| Answer | Meaning for the BSS | Query (lookups, GET by ID) | State-changing submit (activation, status, plan, device, port, number, BAN) |
|---|---|---|---|
| `200` + `Submitted` / `Pending` | accepted, not finished | n/a | keep the record ID; poll its GET |
| `200` + `Success` | done | use it | done (for async records, only once the GET says so) |
| `200` + `Error` (or CNAM `success: false`) | **refused** by AT&T | n/a | final: show the reason; do not resend unchanged |
| `400` Bad Request | **refused**: our request is wrong (field / pattern) | do not retry | do not retry; fix the data |
| `401` Unauthorized | token missing / expired / wrong credentials | get a new token, retry **once**; still `401` → carrier "down", staff alert | same: one retry with a new token is safe (the request was not processed) |
| `403` Forbidden | **refused**: no access (scope, not allowed for our account, network) | do not retry; staff alert | do not retry; staff alert |
| `404` Not Found | **refused**: unknown resource / ID / line | a GET by ID right after a submit may be not yet visible: retry a few times, then give up | do not retry |
| `405`, `406`, `415`, `501` | **refused**: wrong method, headers or content type; not supported | do not retry (a bug in the adapter) | do not retry |
| `503` Service Unavailable | **try again later** | retry with back-off; after N in a row the carrier is "down" (queue, carrier-structure 2.12) | **check first, then resend**: the gateway says it did not handle it, but the BSS still looks up the line (or the record) before resending |
| `500` Internal Server Error | **unclear**: AT&T may or may not have acted | retry with back-off | **unclear: do not resend**; look up the real state first |
| `502`, `504`, timeout, connection reset (not documented) | **unclear** | retry with back-off | **unclear: do not resend**; look up first |

How to "look up first" per request: activation → `GET /service-activation/{id}` if the ID came back, otherwise
`POST /linedetails-sim` (a line on the SIM means it went through; for an eSIM, `POST /subscriber-list` by BAN and
compare with the BSS's lines); status / plan / feature / device change → `POST /linedetails-subscriber-number`
(status, `pricePlan`, `additionalOfferings`, device) or the record's GET; number change → `GET
/number-change/show/{id}`; BAN create → `POST /subscriber-list` cannot show an empty BAN, so an unclear create goes to
staff; **create-port with no `portRequestId` back cannot be looked up** (there is no "find port by number" call) and
goes to staff (question: idempotency of a repeated `x-trace-id`).
- **A `200` is not always success.** Change answers carry `status` + `message` strings; an async record can end in
  `Error` (activation: `serviceActivation.status = "Error"` with the CSI fault in `message`). CNAM answers per number
  (`error` / `success: false` + `cause`). The adapter must read these, as with 321.
- Status strings are not consistent in case (`Success` and `SUCCESS` both appear in Number Change examples): compare
  case-insensitively.

### 2.5 Asynchronous requests (submit, then GET by ID)

| Submit | ID returned | Follow-up | Status values seen in the specs |
|---|---|---|---|
| `POST /service-activation` | `serviceActivation.id` (example "DB record ID") | `GET /service-activation/{id}` | `serviceActivation.status`: `Pending` / `Success` / `Error`; messages "Pending service activation", "Service activated successfully", "`<CSI fault description>`". `serviceQualification.status` (Internet Air only): `Pending` / `Success` / `Error`. |
| `PATCH /status-change` | `statusChangeId` | `GET /status-change/{id}` | `Submitted` ("Your request has been submitted for processing.") → `Success` |
| `PATCH /rate-plan-change` | `ratePlanChangeId` | `GET /rate-plan-change/{id}` | `Submitted` → `Success` |
| `PATCH /line-config/device-change` | `deviceChangeId` | `GET /line-config/device-change/{id}` | `Success` ("Device change successful") in both examples: may finish at once (question) |
| `PATCH /line-config/ban-move` | `banMoveId` | `GET /line-config/ban-move/{id}` | `Submitted` → `Success` |
| `POST` / `PATCH /billing-account` | `id` | `GET /billing-account/addAccount/{id}`, `GET /billing-account/updateAccount/{recordId}` | `Success` |
| `POST /create-port` | `portRequestId` (+ `portRequestNumber`, `teleportPortRecordId`) | `GET /inquire-port/{portRequestId}` | `portRequestStatus` `Success`, `portRequestLineStatus` `Success`, `statusReasonCode` (e.g. `CC`) |
| `POST /number-change/show/npaNxx` (or `change/zipcode`) | `numberChangeId` | `GET /number-change/show/{id}`; the ID is also **input** to the change calls | `Success` / `SUCCESS` |
| `POST /provisioning-request` | only inside the `message` text: "...check the status with the batch-id: `<batch-id>`." | `GET /status-request/{batch-id}` | per line: `profileCheck` `Success`, `ipReservation` `Reserved`, `profileUpdate` `Complete`, `pdpProvision` `Success` |

Answered at once (no record ID): Line Detail, Subscriber List, `update-contact-info`, `resend-ota-profile`,
`reset-voicemail`, `port-eligibility`, `cancel-port`, CNAM, `ip-request`, `cancellation-request` (PDP).

The full list of status values, how long each kind usually takes, and whether AT&T can call us back instead of polling
are not in the specs (questions). Until then the BSS polls the GET with a growing interval (seconds at first, then
minutes), and a request that is still not final after its time limit goes to staff.

## 3. Key identifiers

| Identifier | Field name(s) | Format in the specs | Notes |
|---|---|---|---|
| Foundation account number (FAN) | `foundationAccountNumber` | `^\d{8}$` (e.g. `05375187`) | The top-level customer account. Needed for activation, BAN creation, BAN move, Subscriber List. |
| Billing account number (BAN) | `billingAccountNumber` | `^\d{12}$` (e.g. `287256384335`) | Needed by almost every line call. Created with `POST /billing-account`. |
| Subscriber number | `subscriberNumber` (activation calls it "CTN" in its description) | `^\d{10}$` | The phone number (MDN). |
| SIM / ICCID | `sim` | activation and device change: free string, or the literal **`esim`** for an eSIM; Line Detail: `^\d{18,20}$`; resend OTA: `^\d+$`, 18–20 chars | Line Detail returns it as `deviceInformation.BLDeviceInfo.SIM`. |
| IMEI | `imei` | `^\d{15}$` in activation and device change; `^\d+$` in Line Detail | Line Detail returns billing-level `BLDeviceInfo.IMEI` and network-level `NWDeviceInfo.IMEI`, each with `IMEIType` (e.g. `B8`). |
| EID | `eid` | `^\d{32}$` | eSIM devices: "if known or found". |
| IMSI | `BLDeviceInfo.IMSI` | (e.g. `310410229820797`) | Read-only, Line Detail. |
| Rate plan code | `ratePlanCode` (requests); `pricePlan.pricePlanCode` / `singleUserCode` (Line Detail) | examples `APX1GNS23`, `APX0K5P20`; Line Detail example `SDDVRP` | The plan the line is billed on. |
| Feature codes (SOCs) | `featureCode` (activation, array of strings); `featureCodes` (array of `{add}` / `{remove}` objects); `additionalOfferings[].offeringCode` (Line Detail) | examples `APXBIILDP`, `APXGM611`, `AZIRRLHDF`, `NIRMAPEX`, **`WCAL`**, `DSABR2`, `ZIRRLHDF` | `WCAL` appears only as `{"remove": "WCAL"}` in the examples of Rate Plan Change, Device Change and BAN Move: very likely Wi-Fi Calling (to confirm). |
| Service ZIP | `serviceZipCode` | `^\d{5}$` | Activation, device change, port, number change ("primary place of use service zip code"). |
| Request IDs | `serviceActivation.id`, `statusChangeId`, `ratePlanChangeId`, `deviceChangeId`, `banMoveId`, `numberChangeId`, billing account `id`, `portRequestId` | 24 hex characters in the examples (e.g. `667aae88f4bcc074d3d08b9f`) | Store on the BSS carrier request; they are the only way to read the result. |
| Port identifiers | `portRequestId`, `portRequestNumber` (e.g. `6214022302844408`), `teleportPortRecordId` | | |
| Old / new provider | `oldServiceProvider.localId` / `networkId`, `newServiceProvider.localId` / `networkId` | e.g. `6006`, `6214`, `392A` | Number-portability provider IDs. |
| OCN | `ocn` | e.g. `123A` | CNAM only; required to update a caller name. |

**How a line is addressed in each API**

| API | Line identified by |
|---|---|
| Service Activation | `foundationAccountNumber` + `billingAccountNumber` + `sim` (+ `subscriberNumber` only for a reserved number) |
| Line Detail | `subscriberNumber` (BAN optional), or `sim`, or `imei` |
| Subscriber List | any one of `foundationAccountNumber`, `billingAccountNumber`, `subscriberNumber`, `subscriberNumberStatus` |
| Status Change, Rate Plan Change, Device Change, Update Contact, Resend OTA, Reset Voicemail, Number Change, PDP | `billingAccountNumber` + `subscriberNumber` (both required) |
| BAN Move | `foundationAccountNumber` + `currentBillingAccountNumber` + `targetBillingAccountNumber` + `subscriberNumber` |
| Port Management | create / update: `billingAccountNumber` + `subscriberNumber`; cancel / inquire: `portRequestId` |
| CNAM | `telephoneNumber` only |

So the BSS must keep **each line's BAN** (and the FAN) next to its number. Line Detail returns it
(`account.billingAccountNumber`) when only the number is known.

## 4. BSS functions and the APEX endpoints

Every key of `App\Carriers\Functions::ALL`:

| Key | Function | APEX endpoint(s) |
|---|---|---|
| `sim_status` | SIM status | **Not in the specs.** `POST /linedetails-sim` only finds a SIM that is already on a line; nothing says whether a SIM is valid, free, or ours. |
| `device_check` | Device check | **Not in the specs.** (`POST /linedetails-imei` only finds a line already using the IMEI.) |
| `coverage` | Coverage | **Not in the specs.** (`serviceQualification` in activation is for "AIA-B" Internet Air for Business only.) |
| `line_details` | Line details | `POST /linedetails-subscriber-number`, `POST /linedetails-sim`, `POST /linedetails-imei`; list: `POST /subscriber-list` |
| `usage` | Balance / usage | **Not in the specs.** |
| `activate` | Activate | `POST /service-activation`, then `GET /service-activation/{id}` |
| `esim_profile` | eSIM profile / QR | **Not in the specs** (no QR or activation code). Activation takes `sim = "esim"` + `eid`; `POST /line-config/resend-ota-profile` resends "the Over-The-Air profile" (needs an 18–20 digit SIM). |
| `renew_plan` | Buy / renew plan | **Not in the specs: no purchase or renewal.** The line stays on its rate plan; the BSS keeps the prepaid period itself (section 6.2). |
| `change_plan` | Change plan | `PATCH /rate-plan-change` (`ratePlanCode`), then `GET /rate-plan-change/{id}` |
| `billing_code` | Change billing code | No separate billing code in the specs: the **rate plan code** is what the line is billed on, so a wholesale-rate change is a `PATCH /rate-plan-change` (to confirm). |
| `features` | Add / remove feature (SOC) | `PATCH /rate-plan-change` (`featureCodes[].add` / `.remove`); also possible inside `PATCH /line-config/device-change` and `PATCH /line-config/ban-move` |
| `adjust_balance` | Adjust balance | **Not in the specs** (no balances). |
| `suspend` | Suspend (hotline) | `PATCH /status-change` `mode: "S"` (Suspend). A **hotline** (calls redirected) is not in the specs. |
| `restore` | Restore | `PATCH /status-change` `mode: "R"` (Resume) |
| `deactivate` | Deactivate | `PATCH /status-change` `mode: "C"` (Cancel) |
| `reactivate` | Reactivate | `PATCH /status-change` `mode: "M"` (Restore: "restoring a cancelled subscriber if eligible") |
| `change_sim` | Change SIM | `PATCH /line-config/device-change` (new `sim`, or `esim` + `eid`; `imei` is required too), then `GET /line-config/device-change/{id}` |
| `change_imei` | Change IMEI | `PATCH /line-config/device-change` (`imei`) |
| `change_number` | Change number | `POST /number-change/change/zipcode`; or `POST /number-change/show/npaNxx` → `POST /number-change/change/npaNxx`; or `show/npaNxx` → `POST /number-change/show/npaNxxLine` → `POST /number-change/change/npaNxxLine`; `GET /number-change/show/{id}` |
| `e911` | E911 / Wi-Fi Calling | **No E911 address call in the specs.** The nearest: the subscriber address at activation (`relatedParty[].address`) and `PATCH /line-config/update-contact-info` (the "primary place-of-use address"); Wi-Fi Calling as feature `WCAL` via `PATCH /rate-plan-change`. Whether the place-of-use address is the E911 address: question. |
| `address_validation` | Address validation | **Not in the specs.** |
| `port_in` | Port-in | `POST /port-eligibility`, `POST /create-port`, `PATCH /update-port/{portRequestId}`, `PATCH /cancel-port/{portRequestId}`, `GET /inquire-port/{portRequestId}` |
| `port_out` | Port-out | **Not in the specs** (`portDirection` has values `A`, `B`, `C`, `D` but only `B` = port-in is explained). |
| `family_lines` | Family / pooled lines | **Not in the specs** as a pool API. Lines can share a BAN, and `PATCH /line-config/ban-move` moves a line to another BAN; shared plans ("Mobile Share") would be rate plan codes (question). |
| `voicemail` | Voicemail | `POST /line-config/reset-voicemail` (no password or language fields) |
| `sms` | SMS to the line | **Not in the specs.** |
| `network_tools` | Network tools | Partly: `POST /line-config/resend-ota-profile`; static IP / custom APN through PDP Provisioning. No network refresh / cancel location. |
| `plan_list` | Plan list | **Not in the specs** (no rate plan or feature catalog call). From onboarding (question). |

**In APEX but not in the BSS list:** create / update a billing account (BAN); BAN move; update the line's contact name
and place-of-use address; caller ID name (CNAM); static IP / APN (PDP); NPA-NXX and vanity number search.

Proposed `CarrierCatalog` functions (for when the carrier record is added; not done here):
`line_details` → "linedetails-subscriber-number / -sim / -imei, subscriber-list"; `activate` → "service-activation (async)";
`change_plan` / `billing_code` / `features` → "rate-plan-change"; `suspend` / `restore` / `deactivate` / `reactivate`
→ "status-change S / R / C / M"; `change_sim` / `change_imei` → "line-config/device-change"; `change_number` →
"number-change"; `port_in` → "port-eligibility, create-port, update-port, cancel-port, inquire-port"; `voicemail` →
"line-config/reset-voicemail"; `esim_profile` / `network_tools` → "line-config/resend-ota-profile".

## 5. Endpoints in detail

`*` = required. All calls also need the headers in 2.2.

### 5.1 Service activation: `POST /service-activation`

"Client submits BAN/CTN and relevant parameters for service activation." The answer echoes the request plus
`serviceActivation { id, status, message }`; the result comes from `GET /service-activation/{id}` (same body schema).

| Field | Rules | Meaning / what the BSS sends |
|---|---|---|
| `foundationAccountNumber`* | `^\d{8}$` | EcoMobile's FAN. |
| `billingAccountNumber`* | `^\d{12}$` | The BAN the line goes on (section 6.1). |
| `relatedParty`* | array of objects | The subscriber. Each item: `role` ("Should be subscriber"), `firstName`* (min 1), `lastName`* (min 1), `address`*. |
| `relatedParty[].address` | `city`*, `state`*, `zipCode`* (`^\d{5}$`); optional `addressLine1`, `addressLine2`, `streetNumber`, `streetDirection`, `streetName`, `levelType` (e.g. `FL`), `levelValue` (e.g. `3`), `unitType`, `unitValue`, `structureType`, `structureValue` | The customer's service address (decision 38). Street is optional in the schema but should always be sent (E911 question). |
| `ratePlanCode` | string, **not required** by the schema | AT&T rate plan code for the EcoMobile plan (e.g. `APX1GNS23`). Always send it. |
| `featureCode` | array of strings (note: singular name, plain strings here) | Feature codes to add at activation (e.g. `APXBIILDP`, `APXGM611`); Wi-Fi Calling if it is a feature (`WCAL`?). |
| `serviceQualification` | `{ id, status, message }` | "Only applicable for AIA-B rate plans" (Internet Air for Business). Not for phones. |
| `serviceZipCode`* | `^\d{5}$` | Service ZIP: decides the area code of the new number (assumption: to confirm). |
| `subscriberNumber` | `^\d{10}$` | "Only applicable if there is a known reserved subscriber number. In the response, this represents the assigned subscriber number." How a number is reserved is not in the specs (port-in? question). |
| `imei` | `^\d{15}$` | The phone's IMEI (decision 39: optional in the BSS today; AT&T may need it, question). |
| `sim`* | string; **`esim` for an eSIM device** | Physical SIM: the ICCID. eSIM: the word `esim`. |
| `eid` | `^\d{32}$` | eSIM device EID, "if known or found". |
| `technologyType` | string, examples `LTE`, `GSM`, `UMTS` | Device technology. No `5G` value is listed (question). |

Response / GET: `serviceActivation.status` `Pending` → `Success` / `Error`; `subscriberNumber` is empty while pending
and holds the **new number** once activated; `eid` may be filled in. On `Error`, `message` carries the CSI fault text.

Gotchas: required fields are only FAN, BAN, `relatedParty`, `serviceZipCode`, `sim`; the number arrives only on the
GET; never resubmit after a timeout (look up the SIM with `POST /linedetails-sim` or GET the record first).

### 5.2 Subscriber list: `POST /subscriber-list`

- Body (one of, none marked required): `foundationAccountNumber` (`^\d{8}$`), `billingAccountNumber` (`^\d{12}$`),
  `subscriberNumber` (`^\d{10}$`), `subscriberNumberStatus` (enum `A` = Active, `S` = Suspended). The examples send
  exactly one field each.
- Headers `page_size`, `current_page` (strings, optional).
- Answer: a plain **array** of `{ foundationAccountNumber, billingAccountNumber, subscriberNumber, subscriberNumberStatus }`.
  No total count or "more pages" flag (question). Cancelled lines are not in the status enum (are they listed?).
- Use: daily reconciliation (every line AT&T has on our FAN / BANs vs the BSS lines), finding a line's BAN.

### 5.3 Line details (three lookups)

| Endpoint | Body | Rules |
|---|---|---|
| `POST /linedetails-subscriber-number` | `subscriberNumber`*, `billingAccountNumber` (optional) | `^\d{10}$`; BAN `^\d{12}$` |
| `POST /linedetails-sim` | `sim`* | `^\d{18,20}$` |
| `POST /linedetails-imei` | `imei`* | `^\d+$` |

All three answer the same `LineDetailsResponse` (`subscriber`* and `account`* required):

- `subscriber.subscriberNumber`
- `subscriber.subscriberStatus.subscriberStatus` (example `A`), `.statusReasonCode` (example `EE`), `.statusDate` (date).
  The full list of status and reason codes is **not** in the spec (question); Subscriber List uses `A` / `S`.
- `subscriber.contactInformation.name.firstName` / `lastName`; `.ppuAddress` (Primary Place of Use: `addressLine1`,
  `addressLine2`, `city`, `state`, `zipCode`)
- `subscriber.serviceActivationDate.effectiveDate`
- `subscriber.pricePlan`: `pricePlanCode`, `singleUserCode` (e.g. `SDDVRP`), `recurringCharge` (string, e.g. `0.0`),
  `description`, `effectiveDates.effectiveDate`
- `subscriber.additionalOfferings[]`: `offeringCode`, `offeringDescription`, `effectiveDates.effectiveDate` (the
  features, e.g. to check Wi-Fi Calling is on)
- `subscriber.defaultAPN` (e.g. `PHONE`)
- `subscriber.deviceInformation.BLDeviceInfo` (billing level): `equipmentType`, `technologyType`, `IMSI`, `IMEI`,
  `IMEIType`, `SIM`, `manufacturer.make` / `.model`; `.NWDeviceInfo` (network level): `IMEI`, `IMEIType`, `manufacturer`.
  Comparing the two IMEIs shows when the customer put the SIM in another phone.
- `subscriber.subscriberIndicators.pendingEquipmentUpgrade` (`"true"` / `"false"`)
- `subscriber.pdpInfo[]`: `pdpName`, `ipAddress`, `ipV6Address`, `defaultAPNIndicator`, `pdpEffectiveDate`
- `account.billingAccountNumber`, `account.billingCycleDate` ("Next billing-cycle date")

No usage, balances, E911 address, eSIM state or port-out information.

### 5.4 Rate plan change: `PATCH /rate-plan-change`

| Field | Rules |
|---|---|
| `billingAccountNumber`* | `^\d{12}$` |
| `subscriberNumber`* | `^\d{10}$` |
| `ratePlanCode` | the new rate plan (e.g. `APX0K5P20`); optional (features only) |
| `featureCodes` | array of objects, each `{ "add": "<code>" }` or `{ "remove": "<code>" }` (example: `[{"add": "AZIRRLHDF"}, {"remove": "NIRMAPEX"}, {"remove": "WCAL"}]`) |
| `effectiveDate` | `^\d{4}-\d{2}-\d{2}$`, "the desired date for the rate plan/features change to take effect" |

Answer: `ratePlanChangeId`*, echo, `status` (`Submitted`), `message`. Result: `GET /rate-plan-change/{id}` → `status`
`Success` ("Your request has been submitted successfully."). Not said: whether an empty `effectiveDate` means today,
whether a change is prorated or waits for the bill cycle, which features a plan needs or excludes.

### 5.5 Status change: `PATCH /status-change`

| Field | Rules |
|---|---|
| `billingAccountNumber`* | `^\d{12}$` |
| `subscriberNumber`* | `^\d{10}$` |
| `mode`* | enum **`S` = Suspend, `R` = Resume, `C` = Cancel, `M` = Restore** (API description: "suspending an active subscriber, resuming a suspended subscriber, cancelling an active subscriber, and restoring a cancelled subscriber if eligible") |
| `reasonCode`* | string. **The only value in the spec is `CR`** (in every example, with `mode: S`). No list. |
| `effectiveDate` | `^\d{4}-\d{2}-\d{2}$`, the desired date |

Answer: `statusChangeId`, echo, `status` `Submitted`, `message`. Result: `GET /status-change/{id}` → `status` `Success`.

The overview page adds: status changes are "based on various triggers or criteria, such as **non-payment or customer
request**"; Suspend "temporarily disables the subscriber's access to the service without terminating the account";
Resume "reactivates and restores access without the need for re-registration or account setup"; Cancel "terminates the
service in response to prolonged non-payment or breach of terms of service"; Restore "re-establishes the subscriber's
account and restores the service (**if cancelled within 60 days**)". So the reactivation window is **60 days**.

Still not said: the reason codes for each mode (non-payment, customer request, lost / stolen, fraud, ...), whether a
suspended line is billed, how long it may stay suspended, whether a line can be cancelled from Suspended, whether
Restore keeps the same number, and whether a suspended line can reach any number (hotline / customer care).

### 5.6 Port management (port-in)

**`POST /port-eligibility`**: `subscriberNumber`* (`^\d{10}$`), `serviceZipCode`* (`^\d{5}$`). Answer:
`eligibilityFlag` (`"true"` / `"false"` as a string), `oldServiceProvider { localId, networkId }`,
`newServiceProvider { localId, networkId }`. "Check whether a non-ATT subscriber is eligible for port-in."

**`POST /create-port`** ("initiate a phone number port-in to AT&T from another carrier"):

| Field | Rules |
|---|---|
| `portDirection`* | enum `A`, `B`, `C`, `D`; "**Use B for port-in**" (A, C, D unexplained) |
| `billingAccountNumber`* | `^\d{12}$`: the BAN the number comes to |
| `subscriberNumber`* | `^\d{10}$`: the number being ported |
| `desiredDueDate` | `yyyy-mm-dd` (strict month / day pattern) |
| `serviceZipCode`* | `^\d{5}$` |
| `businessName`* | min 1 (example "TEUM US"): **required even for a consumer** (question: our name or the customer's?) |
| `relatedParty`* | array; each `role`* (`subscriber` or `authorizer`), `firstName`*, `lastName`*, `address` ("required only for role subscriber": `city`*, `state`*, `zipCode`* `^\d{5}$`, `streetInfo { streetNumber*, streetDirection, streetName*, streetType }`, `addressLine1`, `addressLine2`, `unitType`, `unitValue`) |
| `oldServiceProvider`* | `billingAccountNumber`* (`^\d{6,}$`: the old carrier account number, at least 6 digits, **digits only**), `billingAccountPassword`* (1–20 chars: the transfer PIN / password) |

Answer: the request plus `portRequestId`, `portRequestNumber`, `teleportPortRecordId`, `portRequestStatus` (`Success`).

**`PATCH /update-port/{portRequestId}`**: the **whole** create body again (all the same required fields); answer as
create. The header is spelled `-trace-id` in the spec.

**`PATCH /cancel-port/{portRequestId}`**: `subscriberNumber`*, `reasonCode`* ("Use CC"). Answer: `portRequestId`,
`subscriberNumber`, `reasonCode`, `status` (`Success`), `message` ("Port request has been cancelled successfully.").

**`GET /inquire-port/{portRequestId}`**: `portRequestId`, `billingAccountNumber`, `subscriberNumber`, `relatedParty[]`
(role, names, address), `oldServiceProvider { authorizationName, billingAccountNumber, localId, networkId }`,
`desiredDueDate`, `portDirection`, `portRequestStatus`, `portRequestLineStatus`, `statusReasonCode`,
`statusReasonDescription`, `requestRemarks`.

Gotchas: the old account number must be digits (`^\d{6,}$`): some carriers' account numbers contain letters
(question); no list of port statuses or rejection codes; **how the ported number becomes an active line is not said**
(section 6.10).

### 5.7 Number change

1. `POST /number-change/show/npaNxx`: `billingAccountNumber`*, `subscriberNumber`*, `serviceZipCode`* ("primary place
   of use service zip code"). Answer: `numberChangeId`*, `npaNxxInfo { serviceZipCode, serviceArea (e.g. "SCHENCTADY NY"),
   npaNxxList[] (6 digits), status }`.
2. `POST /number-change/change/npaNxx`: `numberChangeId`* (from step 1), `billingAccountNumber`*, `subscriberNumber`*
   (the current number), `npaNxx`* (`^\d{6}$`, from the list), `addressInfo { addressLine, city, state ^[A-Z]{2}$,
   zipCode }` (optional). Answer adds `numberChangeInfo { serviceZipCode, npaNxx, newSubscriberNumber, status }`.
3. `POST /number-change/show/npaNxxLine`: `numberChangeId`*, BAN*, `subscriberNumber`*, `npaNxx`*, `linePattern`
   (`^\d{1,4}$`, "vanity number pattern"), `addressInfo`. Answer: `npaNxxLineInfo { npaNxx, addressInfo,
   npaNxxLineList[] (10 digits), status }`.
4. `POST /number-change/change/npaNxxLine`: `numberChangeId`*, BAN*, `subscriberNumber`*, `newSubscriberNumber`*
   (`^\d{10}$`), `addressInfo`. Answer adds `numberChangeInfo.newSubscriberNumber`.
5. `POST /number-change/change/zipcode`: BAN*, `subscriberNumber`*, `serviceZipCode`*: AT&T picks the NPA-NXX for the
   ZIP. Answer: `numberChangeId`, `numberChangeInfo { newSubscriberNumber, status }`.
6. `GET /number-change/show/{id}`: the record (request and result).

The change calls appear to answer with the new number at once. Afterwards the BSS must re-key the line to the new
number. Fees and limits per line: not said.

### 5.8 Device change (SIM and / or IMEI): `PATCH /line-config/device-change`

| Field | Rules |
|---|---|
| `billingAccountNumber`* | `^\d{12}$` |
| `subscriberNumber`* | `^\d{10}$` |
| `serviceZipCode`* | `^\d{5}$` |
| `imei`* | `^\d{15}$`: **required even for a SIM-only change** |
| `technologyType` | enum `GSM`, `UMTS`, `LTE`; default `LTE` |
| `eid` | `^\d{32}$`, eSIM devices |
| `sim` | the new ICCID, or `esim` for an eSIM device |
| `ratePlanCode` | optional new rate plan with the change |
| `featureCodes` | `[{add}, {remove}]` as in 5.4 |

The overview page: Device Update "update[s] the device IMEI on record", "**enforces any device restrictions that may
apply**" and "facilitates upgrades to eSIM devices".

Answer: echo + `deviceChangeId`*, `status`*, `message`* (example `Success`, "Device change successful").
`GET /line-config/device-change/{id}` returns the record. Not said: what happens when only the IMEI changes and `sim`
is left out (assumption: SIM unchanged), whether a physical SIM can move to an eSIM and back, fees or limits.

### 5.9 Update contact information: `PATCH /line-config/update-contact-info`

In both Line-Configuration and its own spec. "Updates the subscriber's contact name and **primary place-of-use
address**".

| Field | Rules |
|---|---|
| `billingAccountNumber`* | `^\d{12}$` |
| `subscriberNumber`* | `^\d{10}$` |
| `relatedParty`* | **one object** (not an array): `role`* (`subscriber` / `authorizer`), `firstName`*, `lastName`*, `address`* |
| `relatedParty.address` | `city`*, `state`* (2 chars), `zipCode`* (`^\d{5}$`); `streetInfo { streetNumber*, streetDirection, streetName*, streetType }`; `addressLine` (one line, singular); `unit { unitType*, unitValue* }` (e.g. `FL` / `3`) |

Answer (synchronous): `billingAccountNumber`, `subscriberNumber`, `status` (`Success`), `message` ("Update contact
information successful"). The separate spec adds `additionalProperties: false` (unknown fields are refused) and exact
lengths: build to that stricter version. Note the address shape differs from activation (`addressLine1` /
`addressLine2` / `levelType`...) and from create-port (`addressLine1`, `streetInfo`, `unitType` / `unitValue`): the
adapter needs one mapper per API.

### 5.10 Other line configuration

- **`POST /line-config/resend-ota-profile`**: `billingAccountNumber`*, `subscriberNumber`*, `sim`* (digits, 18–20).
  "Force a resend of the subscriber's Over-The-Air profile". Answer: echo + `status`, `message` ("Resend OTA Profile
  successful"). Whether this helps an eSIM that failed to download: question.
- **`POST /line-config/reset-voicemail`**: `billingAccountNumber`*, `subscriberNumber`*. Answer: echo + `status`,
  `message` ("Reset Voicemail successful"). What "reset" does (password, greeting, whole mailbox) is not said.
- **`PATCH /line-config/ban-move`** ("billing account transfer"): `foundationAccountNumber`*,
  `currentBillingAccountNumber`*, `targetBillingAccountNumber`* (both `^\d{12}$`), `subscriberNumber`*, optional
  `relatedParty` (one object: `role` enum `subscriber` / `authorizer`, `firstName`*, `lastName`*, `address
  { addressLine1*, addressLine2, city*, state*, zipCode* }`), optional `ratePlanCode`, `featureCodes`. Answer:
  `banMoveId`, `status` `Submitted`; `GET /line-config/ban-move/{id}` → `Success`. The overview page calls it
  **Transfer of Billing Responsibility (TOBR)**: it "applies rate plan change restrictions and checks contract term
  eligibility" and "**applies any relevant early termination fees**". Moving lines between BANs is therefore not free
  housekeeping (question: fees and contract terms for our lines).

### 5.11 Billing account (BAN)

**`POST /billing-account`** (create):

| Field | Rules |
|---|---|
| `businessName`* | min 1 |
| `taxExemptionRequest` | `"true"` / `"false"` (string) |
| `businessTaxId` | `^\d{2}-\d{7}$` (EIN format); "Required if taxExemptionRequest is true" |
| `foundationAccountNumber`* | `^\d{8}$` |
| `relatedParty`* | array, min 1: `role`* (example "Business Contact"), `firstName`*, `lastName`*, `address`* (`addressLine1`*, `addressLine2`, `city`*, `state`* `^[A-Z]{2}$`, `zipCode`* `^\d{5}$`) |

Answer: `id`, echo, **`billingAccountNumber`** (the new BAN), `status` (`Success`), `message`.

**`PATCH /billing-account`** (update "business name, contact name, address, and account password"):
`businessName`*, `foundationAccountNumber`*, `billingAccountNumber`*, `billingAccountPassword` (min 1), `relatedParty`
(as above). Answer: `id`, echo (the example shows the password echoed back: the BSS must mask it in logs), `status`,
`message`.

**`GET /billing-account/addAccount/{id}`** and **`GET /billing-account/updateAccount/{recordId}`**: the create / update
record (`id`, `businessName`, `taxExemptionRequest`, `businessTaxId`, FAN, BAN, `relatedParty`, `status`, `message`).

There is no "list my BANs" or "read a BAN" call other than these records and `POST /subscriber-list` by FAN.

### 5.12 CNAM (caller ID name)

- **`POST /cnam`** (retrieve): `retrieve`* = 1–100 telephone numbers. Answer `results[]`: `telephoneNumber`*,
  `callerName`, `ocn`, `error` (e.g. "TN is not found").
- **`PATCH /cnam`** (update): `updates`* = `[{ telephoneNumber*, callerName*, ocn* }]`. Answer `result[]`:
  `telephoneNumber`*, `success`* (boolean), `cause` (e.g. "Account Owner Conflict").
- Base URL not given. Where the `ocn` comes from (AT&T's OCN for the number?) is not said. Use: show the customer's
  name on calls they make (optional service).

### 5.13 PDP provisioning (static IP / custom APN)

`POST /ip-request` (`pdpName`*, `ipQuantity`* ≥ 1 → `ipAddressRecord[] { ipAddress, ipAddressType IPv4|IPv6,
ipAddressCode }`); `POST /provisioning-request` (`pdpName`*, `billingAccountNumber`*, `subscriber`* 1–10 items of
`{ subscriberNumber*, ipAddressRecord*, effectiveDate*, lteIndicator* (boolean), defaultAPNIndicator* (boolean) }`; the
answer is only a `message` holding the batch ID); `GET /status-request/{batch-id}`; `POST /cancellation-request`
(`billingAccountNumber`*, `subscriberNumber`*, `pdpName`*, `ipAddress`*, `effectiveDate`). For business / IoT data
lines; not needed for EcoMobile phones.

## 6. How the BSS flows would work on APEX

### 6.1 Accounts: FAN and BAN model

- Every activation needs a **FAN and a BAN** (`foundationAccountNumber`* and `billingAccountNumber`*). The FAN is
  AT&T's account for EcoMobile (assumption: given at onboarding). A BAN is created under it with `POST /billing-account`.
- The specs allow two models:
  - **A. One BAN (or a few) for EcoMobile.** All lines on EcoMobile's BAN(s); each line's own customer name and address
    go in `relatedParty` at activation and in `update-contact-info`. Simple, and AT&T bills EcoMobile per BAN.
  - **B. One BAN per EcoMobile customer account** (decision 38's `EM` accounts). Matches families (several lines on one
    BAN, `ban-move` between them), but `POST /billing-account` requires a `businessName` and asks about tax exemption:
    it is built for business customers, and it adds one call and one AT&T account per customer.
- Working assumption until AT&T answers: **model A**, with the BAN chosen per line and kept on the line. Questions:
  the intended model for a reseller, lines per BAN, tax handling, and **port-out security** (6.11).
- Line Detail gives `account.billingCycleDate`: AT&T bills on the BAN's cycle, not on the customer's prepaid period.

### 6.2 Plan purchase and renewal

- **There is no purchase, top-up or expiry at AT&T.** A line keeps its `ratePlanCode` until it is changed; AT&T bills
  the BAN monthly (`pricePlan.recurringCharge`). So, like the open question for 321, **the BSS runs the whole prepaid
  clock**: payment received → BSS period extended; nothing is sent to AT&T for a renewal on the same plan.
- A plan change with payment = `PATCH /rate-plan-change` (`ratePlanCode`, features), then GET until `Success`.
  `effectiveDate` lets it start on a given day (e.g. at the renewal date); proration is unknown.
- A "renewal" that must reset data allowances is not possible through these APIs: when AT&T resets usage (bill cycle?)
  and what happens at the end of the allowance (throttle, block, overage) are questions. If AT&T's cycle is the
  billing cycle, a customer's prepaid month and AT&T's month will not line up.

### 6.3 Activation

1. Checks before sending (decision 39): SIM in BSS inventory and free. **APEX has no SIM check**: a SIM that is not
   ours or not usable is only found when the activation ends in `Error`. Unless AT&T offers one, the inventory loaded
   from AT&T's SIM files is the only check (setting "every SIM must be in inventory" on for APEX).
2. `POST /service-activation` with: FAN, BAN, `relatedParty[0]` (`role` `subscriber`, customer first / last name,
   service address), `ratePlanCode` (the plan's AT&T code), `featureCode[]` (default features, e.g. Wi-Fi Calling),
   `serviceZipCode`, `sim` (ICCID, or `esim` + `eid`), `imei`, `technologyType`.
3. Store `serviceActivation.id`; the line is "being activated".
4. Poll `GET /service-activation/{id}` until `Success` (take `subscriberNumber` = the new number) or `Error` (show the
   CSI message to staff; the dealer sees a plain reason).
5. Confirm with `POST /linedetails-subscriber-number` (status `A`, plan, features, BAN).

No answer → never resend; GET the record (the ID is known only if the POST answered) or look the SIM up with
`POST /linedetails-sim` before deciding.

**Unpaid activation (decision 40, PWG plan 999).** APEX has no restricted / hotlined starter plan in the specs. Options:
activate only once paid (the "Top-up paid" box required for APEX), or activate and suspend at once (`mode S`) until the
first payment. Which one depends on whether AT&T bills a suspended line (question). Until then: APEX activations only
when paid.

### 6.4 eSIM

- Activation sends `sim: "esim"` and the device `eid` ("if known or found"). **AT&T, not EcoMobile, picks the eSIM**:
  there is no eSIM ICCID to reserve from our stock, unlike PWG / 321 (the BSS routing rule "the next free eSIM of that
  aggregator is reserved" does not fit APEX; the plan still decides that an eSIM goes to APEX).
- **No QR code, activation code or SM-DP+ address** is returned anywhere. The design suggests AT&T pushes the profile
  to the EID (and `resend-ota-profile` pushes it again), so the customer would need the EID at activation and the phone
  at hand. To confirm: how the profile reaches the phone, what happens with no EID, and how the BSS reads the eSIM's
  ICCID afterwards (Line Detail `BLDeviceInfo.SIM`, assumption).

### 6.5 Suspend for non-payment (vs the PWG 888 model)

- PWG (decision 33): the line is moved to the $0 plan 888 and hotlined; the customer keeps their BSS plan.
- APEX: the natural call is `PATCH /status-change` with `mode: "S"` and a non-payment `reasonCode` (the spec only shows
  `CR`), and `mode: "R"` on payment. Open points: is a suspended line billed by AT&T (if yes, a cheaper rate plan while
  suspended, as with 888, may be worth it: `PATCH /rate-plan-change` to a "suspend" plan if AT&T has one); how long a
  line may stay suspended; does the customer hear a message or reach care (no hotline in the specs).
- Return after payment: same plan → `mode R` only; different plan → `rate-plan-change` first (GET until `Success`),
  then `mode R` (decision 37 order: plan confirmed before service is given back).
- The expiry check, grace days and deactivation (decision 35) stay in the BSS; APEX only receives S / R / C.

### 6.6 Customer suspend / hotline (decision 41)

Lost / stolen or customer request: `mode: "S"` with the matching reason code (to get from AT&T), `mode: "R"` to lift
it. A real **hotline** (calls only to one number) is not in the specs. The BSS keeps the reason (customer vs
non-payment) itself, since both are `S` at AT&T, and a non-payment resume must not lift a customer's lost-phone
suspension (keep the BSS's "hotlined" state and only send `R` when neither reason remains).

### 6.7 Deactivate, cancel, reconnect

- Deactivate (end of grace, decision 35): `PATCH /status-change` `mode: "C"` (optionally with `effectiveDate`).
- Reconnect within the reactivation window: `mode: "M"` ("restoring a cancelled subscriber if eligible"). The overview
  page sets the window: **within 60 days of cancellation**. So the BSS's "reactivate within" for APEX plans must be at
  most 60 days. Whether the same number is kept and any fee are not said.
- Subscriber List only knows statuses `A` and `S`. The overview page says Line Details shows whether a line is
  "active, suspended, or cancelled", so a cancelled line can be looked up there (its status letter is not given:
  presumably `C`, to confirm).

### 6.8 Wi-Fi Calling and E911

- `WCAL` is in the examples only as a feature being **removed**: very likely the Wi-Fi Calling feature code. Add:
  `featureCode: ["WCAL", ...]` at activation, or `PATCH /rate-plan-change` `featureCodes: [{"add": "WCAL"}]`;
  remove: `{"remove": "WCAL"}`. Check: Line Detail `additionalOfferings[].offeringCode`.
- **No E911 address field exists.** The addresses AT&T holds per line are the subscriber's address at activation and
  the "primary place-of-use" address (`update-contact-info`, Line Detail `ppuAddress`). Whether AT&T uses the PPU
  address as the Wi-Fi Calling emergency address, or whether the customer must enter it on the phone (common for AT&T
  Wi-Fi Calling), must be confirmed before Wi-Fi Calling is offered on APEX.
- BSS mapping for now (decision 42): the service address = the activation `relatedParty` address; "Update E911
  address" on the line page = `update-contact-info` (to confirm). The Telgoo5 "OFF then ON" rule does not apply.

### 6.9 Voicemail, number change, SIM / device change

- Voicemail reset: `POST /line-config/reset-voicemail` (BAN + number only).
- Number change: simplest is `POST /number-change/change/zipcode`; with a choice, `show/npaNxx` → `change/npaNxx`, or
  `show/npaNxxLine` → `change/npaNxxLine`. The BSS then updates the line's number (and CNAM if used).
- SIM change and IMEI change are the same call, `PATCH /line-config/device-change`; the **IMEI is required**, so a SIM
  swap needs the phone's IMEI (Line Detail `NWDeviceInfo.IMEI` can supply the current one). eSIM swap: `sim: "esim"` +
  `eid`.

### 6.10 Port-in

1. `POST /port-eligibility` (number + ZIP): stop if `eligibilityFlag` is `"false"`.
2. `POST /create-port` (`portDirection: "B"`, BAN, number, ZIP, `businessName`, subscriber + authorizer, old account
   number and PIN). Store `portRequestId`.
3. Poll `GET /inquire-port/{portRequestId}` (`portRequestStatus`, `portRequestLineStatus`, `statusReasonCode`,
   `statusReasonDescription`); fix with `PATCH /update-port/{id}` (whole body); give up with `PATCH /cancel-port/{id}`
   (`reasonCode: "CC"`), and auto-cancel after 30 days (carrier-structure 2.9).
4. **Not said: how the SIM and plan are attached.** Create-port has no `sim`, `ratePlanCode` or device fields, and
   activation has `subscriberNumber` "only applicable if there is a known reserved subscriber number". The likely
   order is create-port, then `POST /service-activation` with `subscriberNumber` = the ported number (before or after
   the port completes?): **to confirm with AT&T**, together with whether a temporary number is used meanwhile.

### 6.11 Port-out

- Nothing in the specs: no port-out validation call, no notification. AT&T presumably validates a port-out itself
  against the **BAN and the BAN password** (`billingAccountPassword` in `PATCH /billing-account`).
- With model A (one BAN for many customers), every customer would share one account number and password: anyone who
  learns them could port out any EcoMobile number, and the customer's own `EM` account PIN (decision 38) would not be
  used. **This must be settled with AT&T before going live** (per-line transfer PIN? per-customer BAN?).
- The BSS learns a number has left only by polling (Subscriber List / Line Detail) unless AT&T notifies (question).
  After a port-out: carrier-structure 2.10 (stop renewals, mark ported out, free the SIM).

## 7. What is missing from the specs

| Missing | Why the BSS needs it |
|---|---|
| SIM status / SIM inventory (valid, free, ours, eSIM or physical) | Activation checks (decision 39), SIM lookup page |
| SIM files (delivery of SIM batches) | BSS inventory and routing (physical SIM decides the carrier) |
| Device compatibility / unlock / eSIM capability by IMEI | Activation, BYOD |
| Coverage by ZIP / address | Sales and activation |
| Usage and balances (data / voice / SMS) | Support, My Account, plan limits, wholesale review |
| CDR / usage files | Reconciliation and wholesale optimization (as PWG's CDRs) |
| Wholesale invoice (format, per-line detail) | Reconciliation (carrier-structure 2.13) |
| Rate plan and feature (SOC) catalog | Carrier plans list (`plan_list`), feature rules |
| Equipment catalog (named on the overview page, no API given) | Device lists, possibly device check |
| The *Sandbox* page (in the site menu, not sent) | Testing without UAT access |
| eSIM QR / activation code / profile status | eSIM delivery to the customer |
| E911 address (and address validation) | Wi-Fi Calling (decision 42) |
| Hotline / redirect while suspended | Non-payment and lost-phone suspensions |
| Port-out validation and notification | Port-out rules (carrier-structure 2.10) |
| Number reservation before activation | Activation `subscriberNumber` "known reserved number" |
| SMS to the line, network refresh / cancel location | Support tools |
| Status and reason code lists; port status / rejection codes; error codes | Status mapping, plain messages for dealers |
| Callbacks / webhooks for async results | Avoid polling |
| Rate limits, idempotency of a repeated `x-trace-id` | Request queue (carrier-structure 2.12) |
| Any URL for CNAM (the other production URLs are on the Mobility Endpoints page) | CNAM |

## 8. Notes for the adapter (proposal, not built)

- One `ApexSupplier` behind the `Supplier` interface; one small client per API host (11 hosts), sharing the token.
- `x-trace-id` = the BSS request's transaction ID (UUID) on every call; keep AT&T's `transactionId` / `traceId` from
  error bodies in the log.
- Every change is a two-step carrier request: submit (keep the returned ID), then poll the GET until a final status
  (`Success` / `Error`, compared case-insensitively). The BSS queue (carrier-structure 2.12) already fits: the request
  stays "sending" until final.
- Queries (Line Detail, Subscriber List, GET by ID, eligibility, NPA-NXX lists) may be retried; submits never
  blindly.
- Store per line: FAN, BAN, subscriber number, SIM (or eSIM ICCID once known), IMEI, EID, rate plan code, features.
- Mask in logs: subscriber names and addresses, old-carrier `billingAccountPassword`, `billingAccountPassword` (echoed
  by the billing-account answer), the token.
- `Supplier` methods that have no APEX call (`querySim`, `purchasePlan`, `changeBillingCode`, `adjustBalance`, ...)
  answer "not offered by this carrier", as for other carriers.
- Network: calls go through the VPN / dedicated line AT&T sets up (Getting started, step 1), not the public internet.

## 9. Where AT&T's pages and the specs disagree

| Topic | Pages | Specs | BSS choice until AT&T confirms |
|---|---|---|---|
| Credentials on each request | Getting started: `client_id` / `client_secret` headers (from `userName` / `userPassword`). JWT page: keep sending them "where required", **and** (Important Note) they are "sunset ... must not be included in any API request" | Only `Authorization: Bearer` on every operation | Bearer token only |
| Credentials for the token | JWT page: new client ID / secret issued for the token flow; old ones do not work | Token URL and "credentials provided during onboarding" | Ask for token-flow credentials only |
| Production URLs | Given for all ten APIs and Service Qualification | Missing for Subscriber List, Line Detail, PDP; no URL at all for CNAM | Use the page |
| Line Details host | UAT `uat-subscriber-details-eapi`, production `att-subscriber-details-eapi` | UAT only, same as the page | Use the page; confirm the production name |
| CNAM | Not on the Endpoints page; listed in the menu | Spec exists, "contact AT&T for endpoint" | Ask |
| Service Qualification | Endpoints page and menu; FAQ about fiber | No spec sent | Not needed for phones |
| HTTP codes | 200, 401, 404, 406, 415, 500, 501, 503 | adds 400, 403, 405 | Handle all (2.4) |
| Line Details lookups | Overview: by subscriber number, **subscriber status**, SIM, IMEI | Only number, SIM, IMEI (status is Subscriber List) | Specs |
| Token lifetime | Not given | ~3599 s (one spec) | Refresh before expiry; on `401` |
| Reactivation window | Restore if cancelled within 60 days | "if eligible" | 60 days |
| Port page | "real-time tracking" of port status | GET by `portRequestId` only; no notifications | Poll |
| `x-trace-id` on `PATCH /update-port/{portRequestId}` | — | spelled `-trace-id` | Send `x-trace-id` |

The FAQ page answers only fiber / Service Qualification questions; it answers none of the mobile questions in the
checklist.
