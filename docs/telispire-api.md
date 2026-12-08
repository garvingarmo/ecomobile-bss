# Telispire (Verizon network): API study

Owner, Dec 6 2026: Telispire is the **4th carrier**, an aggregator for the **Verizon** network. First study, from the
public service description only: <https://wirelessprovisioning.com/desktopmodules/telispire.webservices/mdnservices.asmx>
(WSDL: `?WSDL`). All 239 operations with their inputs: [telispire-operations.txt](telispire-operations.txt).
Never dealer- or customer-facing (aggregator names stay internal).

## How it works

| | |
|---|---|
| Protocol | SOAP 1.1 / 1.2 (also plain HTTP POST form), one URL, `urn:telispire:MdnServices`. ASP.NET web service. |
| Sign-in | `username` + `password` in **every** request body (no token). Kept in `.env` / Settings → Integrations as keys. |
| Errors | Mostly SOAP faults (exceptions) for void operations; some return `hasError` / `errorNumber` / `errorText`, others a `VerizonAck {ErrorNumber, ErrorText, ReferenceNumber}`. `ErrorMessage_Search` turns a carrier error into a friendly message. |
| Async | `_Async` operations take `referenceNumber` + `callbackURL`: Telispire calls us back when Verizon finishes (like APEX). Needs a public callback endpoint on the BSS, signed or IP-limited. |
| Test system | None seen. **Ask Telispire** for a sandbox URL or test lines. |
| Line record | Most answers return a `Wireless` record: MDN, MIN, ESN (IMEI), ICC, IMSI, Status, RatePlan, Features, FeaturePlan, AccountNumber, ActivationDate, DisconnectReason, ResellerPricePlan … |

Telispire's operations cover Verizon, AT&T and T-Mobile (`ATT_*`, `TMO_*`), but our account is for **Verizon** only.

## Two ways to run a Verizon line: the key question for Telispire

1. **Prepaid (Telispire runs the plan clock).** Activate with an `activationPlanId` (`VerizonPrepaid_Activate_Async2`),
   then `Replenish_NoPin2(mdn, PlanId)` renews; Telispire keeps the balance and end date (`GetBalance_3` → minutes,
   SMS, KB, `EndDate`, unlimited flags) and suspends / disconnects by itself (`PinPlanSummary`: `SuspendDays`,
   `DisconnectDays`). Autopay plans, stacked PINs and cash balance are Telispire features.
2. **Gateway / VBOS (we run the plan clock).** Activate with a Verizon rate plan and packages
   (`VerizonGateway_Activate`: `vbosRatePlan`, `vpRateplan`, `vpData`, `vpSMS`, `vp4G` … each a
   `VbosPackage {PackageName, MRC, InstallDate}`), change with `ChangePackageOnMDN` / `ChangePackagesOnMDN`, and the BSS
   suspends / restores itself (`SuspendMDN`, `RestoreMDN`, `Verizon_Hotline`).

The BSS runs the prepaid clock for its own lines (decision with PWG and APEX), so **mode 2 (Gateway)** fits the BSS
like PWG's billing codes. If our account is mode 1, renewal is a `Replenish` call per period and Telispire's own clock
must be lined up with ours. **Ask Telispire which mode our account has**, and the list of plans / packages we may use.

## BSS functions → Telispire operations (Verizon)

| BSS function | Telispire operation | Inputs (besides username, password) |
|---|---|---|
| Coverage | `VerizonCoverage_Check` | zipcode → City, State, RateCenter, CoveragePercent |
| SIM check | `Verizon_ValidateICC` | icc → hasError, errorNumber, errorText |
| Device check (IMEI) | `Verizon_ValidateDevice` / `Verizon_ValidateByod` | esn (= IMEI), is4G |
| Activate (prepaid) | `VerizonPrepaid_Activate_Async2` | accountNumber, npanxx (area code + exchange for the new number), esn, icc, activationPlanId, autopayPlanId, verizonAccount, referenceNumber, callbackURL |
| Activate (gateway) | `VerizonGateway_Activate` | npanxx, esn, icc, vbosRatePlan, packages (`VbosPackage`), referenceNumber, callbackURL |
| Activate with port-in | `VerizonPort_ActivatePrepaid_Async3` / `Verizon_ActivatePort2` | mdn, esn, icc, port (`Port`: old carrier, account, PIN as Password, name, address) |
| Port-in check / status / cancel | `Verizon_SubmitPortValidation` → `Verizon_CheckPortValidationResults`; `Verizon_PortInInquiry`; `Verizon_UpdatePortIn`; `Verizon_CancelPortIn` | MDN; refNumber |
| Port-out PIN | `PortOutPin_Get` | mdn → Pin, Expires |
| Line details | `Verizon_LineInquiry` (live from Verizon), `GetWirelessByMDN`, `Verizon_GetMDNAndPackages` | mdnOrEsn → rateplan, status, features, make, model |
| Balance / usage | `GetBalance_3`, `GetUsageSummary`, `CallRecords_List` | wirelessMdn; dates |
| Renew plan (prepaid) | `Replenish_NoPin2` | mdn, PlanId → new EndDate, balances |
| Change plan | `ChangePackageOnMDN(_Async_V2)` (gateway) / `VerizonPrepaid_ChangeMode` (prepaid, newPlanId) | MDN, oldPackage, newPackage |
| Suspend / restore | `SuspendMDN`, `RestoreMDN` (+ `_Async`) | MDN |
| Hotline (non-payment, customer request) | `Verizon_Hotline`, `Verizon_HotlineWithType` | mdn, hotlineNumber, hotlineType (**ask** the values; how is it lifted?) |
| Deactivate / reconnect | `DisconnectMDN`, `ReconnectMDN` | MDN (+ newESN, newICC) |
| Change SIM / device | `ICCSwap_Async` (useESim), `ESNSwap_ICC` | MDN, newICC, newESN |
| Change number | `VerizonMDNSwap_Async` | currentMDN |
| E911 address (Wi-Fi Calling) | `Verizon_GetWifiAddress`, `Verizon_SaveWifiAddress` | accountNumber, mdn, address1, address2, city, state, zip |
| Add / remove features (Wi-Fi Calling, …) | `VerizonPrepaid_AddFeatures`, `VerizonPrepaid_RemoveFeatures`, `Verizon_SwapFeatures` | MDN, features (Verizon feature codes) → VerizonAck. **Removing a feature is in the API**, unlike PWG. |
| Data block / unblock | `Wireless_BlockData`, `Wireless_UnblockData` | mdn |
| Voicemail / network resets | `Verizon_ResetVMPassword`, `Reprovision_ResetData`, `…ResetVoice`, `…ResetVoicemail`, `…ResetMMS` | mdn |
| Sync with Verizon | `VerizonSync` | accountNumber, mdn |
| Sign-in test (Test button) | `ValidateUser` | → text; read-only |
| Our lines | `GetMDNs` | → all our MDNs (for a reconciliation like the PWG MDN snapshot) |

## Questions for Telispire (checklist)

1. Prepaid or Gateway (VBOS) account? Which operations are we allowed to use?
2. Our plan IDs (prepaid) or Verizon rate plans and packages (gateway), with their costs; how plan changes take effect
   (immediately or at the end of the period).
3. Test system: URL, test credentials, test SIMs / IMEIs.
4. Is the API limited to our server's IP? (Give them the VPS address.)
5. Callbacks: what they POST to `callbackURL`, how to verify it is them (signature, IP list), retries.
6. Hotline: `hotlineType` values, chargeable or not, and how to remove a hotline (no `RemoveHotline` seen: `RestoreMDN`?).
7. Wi-Fi Calling: the Verizon feature code(s) to add / remove, and whether `Verizon_SaveWifiAddress` must come first.
8. eSIM: `ICCSwap_Async useESim`: how the QR / activation code is returned on activation and swap.
9. Error list: numbers and texts (or rely on `ErrorMessage_Search`).
10. Usage / CDR files for billing and reconciliation (`CallRecords_GenerateFile`?), and a daily line list.
11. Account number: one Telispire `accountNumber` for all our lines, or one per customer?

## Next steps

- Owner: ask Telispire the questions above; enter the username and password later in Settings → Integrations (never in chat).
- Done Dec 8 2026: `telispire` in the carrier catalog (onboarding, network `vzw`), Settings → Integrations → Telispire
  (username, password, Test button = `ValidateUser`), `App\Suppliers\Telispire\Client` (SOAP 1.1).
- Then: a supplier like PWG's, starting with the read-only operations, once Telispire answers the questions.

## Password rotation (owner, Dec 8 2026)

Telispire locks a user whose password is older than 30 days. `membership.asmx` `ChangePassword` (SOAP 1.1,
namespace `http://tempuri.org/`): username, password, newPassword → hasError, errorMessage, passwordExpires.

- `telispire:rotate-password` runs daily at 04:23 (scheduler) and changes the password on the 1st of the month, or
  when the last change is 25+ days old (a missed 1st). `--force` changes it now; Settings → Integrations → Telispire
  has "Change the password now" (authenticator code + reason).
- New password: 20 random characters (upper, lower, digits, symbols). Saved encrypted as "pending" **before**
  Telispire is asked, so a lost answer never loses it: the next run signs in with the pending one to learn which
  password Telispire has. After a change, the BSS signs in with the new password to check it.
- History keeps only the length; logs never the password. A failure shows on the Telispire page (Last run) and in the
  log as an error.
- The Telispire user must be used by the BSS only: anything else using it is locked out on the 1st.
