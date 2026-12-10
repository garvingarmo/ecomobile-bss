# NetworkIP: international calling (owner, Dec 9 2026)

- Every line has a NetworkIP **PIN** in its profile, used or not; the PIN is **linked to the line's phone number**; when
  the number changes the new number is linked (the old one stays until NetworkIP's docs give the removal call).
- International calling **top-ups** have a retail value and can be bundled free in plans: **Unlimited ILD**, **PayGo**,
  **Promo** (top-up type "International calling", kind on the top-up's page).
- Lines Telgoo5 runs: Telgoo5 handles NetworkIP. Lines the BSS runs (PWG, `services.networkip.carriers`): the BSS
  (`App\Ild\IldService`): on a line's start or number change, and `ild:ensure` every 15 minutes (retries, slower after
  each failure). Staff: line page > International calling (PIN status, Create / re-link now, give a top-up paid or free).

**Protocol** (from the dealer portal's old connection, ILDController on branch archive/before-cleanup-2026-11; removed
Nov 2026): form POST to `https://api.networkip.net/mobileopild/` with `username`, `check` = md5(check key + account or
phone number), `method`, `customer`, `dnisSet` ECOMOBILEAPI; answer `key=value&...`, `faultCode=0` = success.
- `createAccount` (account = the line's number; retailPlan PAYGo, ildRatePlan PAYGo, promoRatePlan Promo,
  unlimitedRatePlan Unlimited, inboundUnlRatePlan PAYGo, pinStatus A, balances 0, subCustomer)
- `findPinByRegisteredPhoneNumber` (phoneNumber), `addRegisteredPhoneNumber` (pin, phoneNumber, securityCode '')
- `requestAccountReload` (account, adjustment = retail value, transCode, retailPlan): Unlimited = UILD, PayGo = RILD, Promo = PILD
  (Telgoo5's ILDTOPUP list, Dec 9 2026). The 9 top-ups: database/data/ild-topups.json.

**Waiting for NetworkIP's full API documentation** (requested by the owner): PayGo and Promo transaction codes (set on
Settings > Integrations > NetworkIP once known), removing an old number, balance / status queries, and how ILD use is
billed. Keys: the same as the dealer portal's (username, check key, customer, sub-customer), entered on the Integrations
page. Switched off until the owner turns "PINs for BSS lines" on.

**NETIP account ID** (owner, Dec 9 2026): Telgoo5 shows it on the customer (e.g. 6196777775 → 10000897) but its
customer_info API does not return it. NetworkIP does: `findPinByRegisteredPhoneNumber` by the line's number (read-only),
shown on Telgoo5 lookup > International calling (NetworkIP) once the keys are in (PIN creation can stay off). At
switch-over the BSS takes each customer's existing account from NetworkIP this way instead of creating a new one.

## Lifecycle (owner, Dec 10 2026; Nitrogen API reference)

| Line event | NetworkIP call | Check built on |
|---|---|---|
| Activation | createAccount: account ID 20000001 upward (20000000 + the line's NetworkIP record; Telgoo5 keeps its own numbering), reference1 = the line's EcoMobile enrollment ID; then addRegisteredPhoneNumber | account; phone number |
| MDN change | removeRegisteredPhoneNumber (old), addRegisteredPhoneNumber (new) | phone number |
| Deactivation | removeRegisteredPhoneNumber; the account stays tied to the enrollment | phone number |
| Reactivation | addRegisteredPhoneNumber on the same account | phone number |
| Activation / renewal | requestAccountReload for international calling bundled in the plan (once per period) | account |
| Profile, Test | findAccountByRegisteredPhoneNumber, then findPinByRegisteredPhoneNumber; getAccountDetails by ID | phone number; account |

Permissions the login needs (each method has its own): pnrGetPinDetail (lookups), apiBlackFriday (createAccount),
pnrAddVirtualPin (add number), pnrDelVirtualPin (remove number), apiReqAcctReload (reloads). 7001 = not granted.
Lines run by Telgoo5: Telgoo5 does all of this; the BSS only reads.
