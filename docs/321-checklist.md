# 321 Communications: checklist for the onboarding call

Staff-only. Started Dec 3 2026 from 321's API document (321communications API v1, 43 POST endpoints under
`/api/tmo/v1/`). Tick each item and write 321's answer under it. Never write keys or passwords here.

## 1. Commercial and billing

- [ ] How are we billed: per active line per month, per day, by plan code, by usage? Price list per plan code?
- [ ] Is a suspended (hotlined) line billed? A deactivated one? From / until which day?
- [ ] Invoice: how often, and in what form (PDF, CSV, per-line detail)? We need per-line detail to reconcile.
- [ ] Is there a prepaid balance or deposit with 321, or do they invoice after the month?
- [ ] Minimum commitments, activation fees, port-in fees, SIM / eSIM costs.

## 2. Plans and the monthly period

- [ ] Does a line stay on its plan code until we change, suspend or deactivate it, or does the plan **expire** by
      itself (as with PWG and BlueConnects: Purchase Plan, airtime expiry)?
- [ ] Do the data / minutes / text allowances reset on a cycle? Which day: activation day, calendar month, bill cycle?
- [ ] How do we renew a line for another month: nothing, `Products` (ReplaceProduct / ModifySubscriberBucket),
      `AdjustBalance`, or something else?
- [ ] `QuerySubscriberUsage` mentions a "wallet": what is it, and do we use it?
- [ ] `QueryPhonePlans`: the list of plan codes (plan_soc) available to EcoMobile, with data, high-speed amount,
      hotspot, international, and wholesale cost. Can we get our own codes (e.g. a $10 plan)?
- [ ] Add-ons: data top-up (`AdjustBalance` bucket A additional / B base pack), international, hotspot: codes and costs.
- [ ] What happens at the end of the allowance: throttled, blocked, or overage?
- [ ] **Pooled (family) plans**: can several lines share one data / talk / text pool on your side (`QueryPoolUsage`)?
      How is a pool created, and how are lines added or removed?

## 3. Activation, eSIM and SIMs

- [ ] eSIM: when we activate an eSIM ICCID from our list, how do we get the **activation code / QR code** (SM-DP+
      address + matching ID) for the customer? In the activation answer, in `SubscriberInquiry`, or in the SIM file?
- [ ] SIM and eSIM files: format and columns, and how we receive new batches.
- [ ] `ActivateSubscriber` vs `ActivateSubscriberWithAddress`: which one should we use? Is the E911 address required
      at activation?
- [ ] Does activation finish in the answer (phone number returned), or can it still be pending afterwards?
- [ ] The `label` field: free text for our own reference (e.g. our account number)? Length limit?
- [ ] Choosing a number: `NGPInquiry` gives NGPs with available numbers per ZIP. Does `zip` in activation pick the
      area code, or should we pass an NGP?
- [ ] Device check: does `QueryDevice` tell us eSIM, VoLTE, Wi-Fi Calling support and blacklist status?

## 4. Port-in and port-out

- [ ] `CreatePortIn` vs `CreatePortInByPlanSOC`: which one should we use?
- [ ] Port-in fields (account number, PIN, name, address): the full model, and the usual rejection codes.
- [ ] How long does a port usually take, and how should we follow it: poll `QueryPortInStatus` (how often), or a
      notification?
- [ ] Port-out: how are we told a number has left? Who calls `PortOutDeactivation`, us or 321? What does
      `PortOutValidation` check (account number / PIN we keep)?

## 5. Lifecycle

- [ ] `SuspendSubscriber` (hotline) vs `DeActivateSubscriber`: how long can a line stay suspended? After deactivation,
      how long can it be reactivated (`ReActivateSubscriber`) on the same number?
- [ ] `RestoreSubscriber`: immediate?
- [ ] Wi-Fi Calling: is it a feature code added with `Products`, or on by itself once `UpdateE911Address` is done?
- [ ] `ChangeSIM` / `ChangeIMEI` / `ChangeMSISDN`: any fees or limits?

## 6. Technical

- [ ] **Test environment**: is there a sandbox address and test credentials? The document lists production only.
- [ ] **Rate limit**: transactions per second / per minute, per client or per IP.
- [ ] Do they **allow-list our server's IP** address? (The OpenAPI spec could not be downloaded from our side.)
- [ ] **Notifications (webhooks)**: can 321 post events to a web address of ours (port-out, port-in complete, usage
      threshold, device change, suspension)? Format and how they are signed.
- [ ] **transaction-id**: if we send the same transaction-id twice (a retry after a timeout), does 321 reject the
      second one or return the first result? Is there a way to look up a request by transaction-id?
- [ ] Where are their API servers hosted (city / cloud region)? The BSS region is chosen to be close to them.
- [ ] Timeouts: how long can a state-changing call take? What should we do when we get no answer?
- [ ] The full error-code list (codes like `GENS-0420` in `result[]`), and which ones are safe to retry.
- [ ] A copy of the current `swagger.json` and notice of API changes.
- [ ] Credentials: how many client-id / key pairs (e.g. test and production), rotation, and who at EcoMobile holds them
      (stored only on the BSS server, never in chat or code).

## 7. Support and operations

- [ ] Support contact and hours; how to open a ticket (quote the transaction-id).
- [ ] Their staff portal: can EcoMobile staff look up lines there?
- [ ] Planned maintenance notices; status page.
- [ ] `QueryCIM` (customer-impacting messages): what do they contain, how often should we check?
