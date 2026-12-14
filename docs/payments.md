# Payments: Stripe and Payflow Pro (owner, Dec 12 2026)

**Cards are kept as gateway tokens, never as numbers.** The card number and CVV are typed into the gateway's own
secure field and go from the browser to the gateway; the BSS keeps the token, brand, last 4, expiry and billing ZIP.
The CVV is never stored anywhere (PCI DSS). With the token the BSS charges, runs autopay and refunds.

| Gateway | Used for | Token the BSS keeps |
|---|---|---|
| **Payflow Pro** (EcoMobile's own PayPal account) | Telgoo5 charges customers' cards through it today; the BSS can charge the same cards (reference transactions) | PNREF of the card's last approved transaction (ORIGID next time) |
| **Stripe** | Accounts the BSS runs (direct) | Customer `cus_…` + payment method `pm_…` |

Keys: Settings > Integrations > Stripe / Payflow Pro (entered there, encrypted, never shown again; never in chat).
Each has a read-only Test: Stripe reads the balance (says live or test mode); Payflow sends a $0 authorization without
a card, which checks the login only (RESULT 1 or 26 = login refused; any other answer = accepted). Nothing is charged.

## Steps

1. ✅ Integrations: keys, mode, Test (`app/Payments/Stripe.php`, `app/Payments/Payflow.php`).
2. ✅ Customer cards (`customer_cards`: gateway, token (encrypted), brand, last 4, expiry, billing ZIP, main card, Telgoo5
   card ID). Payflow card entry (`App\Payments\PayflowCards`): the BSS gets a secure token (TRXTYPE A, $0,
   CREATESECURETOKEN), the card form posts straight to Payflow Link (Transparent Redirect, SILENTTRAN), Payflow verifies
   the card and sends the browser back to `/payments/payflow/return` (no session there: the cross-site post carries no
   staff cookie); the BSS confirms the PNREF with an inquiry (TRXTYPE I) before keeping it. Billing tab: Cards on file,
   Add a card (verified caller), Make main, Remove (CSR Manager). PayPal Manager must allow secure tokens
   (Service Settings > Hosted Checkout Pages > Set Up: Enable Secure Token = Yes). Stripe card entry: with step 4.
3. 🟨 Telgoo5 accounts (owner, Dec 12 2026: a card of an account run by Telgoo5 goes through Telgoo5's functions, not
   Payflow directly). Done: the card list mirrors Telgoo5's saved_card_list (`App\Payments\Telgoo5Cards`, gateway
   "telgoo5", on the account holder's line); Add a card = a BSS form → add_card (the number and CVV pass through only:
   masked in the call log, never flashed back to the form, never stored); Make main = update_card with the card ID only;
   Remove = remove_card, refused for the card Telgoo5's autopay charges. Autopay on / change card (set_autopay, PLAN, on
   the holder line's plan code; a saved card by Telgoo5's customer_token / payment_token, or a typed card) and cancel
   (cancel_autopay). Pay by card (`Telgoo5PaymentController`): money into the line's wallet (add_wallet CREDIT_CARD,
   typed card only: Telgoo5's API has no saved-card option there; family renewals go to the main line as before), then
   renew from the wallet if asked; a top-up add-on (add_topup CREDIT_CARD, saved card or typed). A saved card Telgoo5
   gives no payment token for cannot be charged from the BSS (the form says so). CSR Manager, verified caller. Was: add_card / saved_card_list / update_card / remove_card, add_topup, set_autopay / cancel_autopay
   with the Payflow tokens (same gateway account as Telgoo5), the BSS card list kept in step with Telgoo5's.
4. ✅ Direct accounts (owner, Dec 14 2026). Add a card: Stripe when "Card payments through Stripe" is on (Stripe Elements:
   the BSS makes the Stripe customer and a SetupIntent; Stripe's field and script are allowed on that page only; the
   page sends the SetupIntent ID, confirmed with Stripe before the pm_/cus_ tokens are kept), else Payflow's form.
   Charge a card (`App\Payments\CardCharges`, Billing tab): Stripe PaymentIntent off session / Payflow sale by
   reference, each recorded in `card_charges` with our reference (never sent twice; idempotency key / request ID),
   paid into the account wallet; declined or unclear = nothing credited. The Payflow card's reference moves to the
   newest approved sale (references last about a year). Refund (CSR Manager): taken from the wallet, then refunded to
   the card (Stripe refund / Payflow credit); if the processor refuses, the wallet gets it back (reversal).
5. ✅ BSS autopay for direct accounts (`App\Billing\Autopay`, `autopay:run` hourly at :07). For an account with autopay
   on: lines due within Settings > Plans and lifecycle "Autopay charges the card (hours before expiry)" (default 24),
   prepaid, run by the BSS, plan allows autopay → the main card (Stripe / Payflow, payments switched on, not expired)
   is charged for the renewals' total minus the wallet; one try per account per day (reference autopay-<id>-<date>);
   at expiry `lines:suspend-expired` renews from the wallet as always. A declined card or no card puts an "Autopay: …"
   note on the line (cleared on the next success). Staff: Billing > Autopay (CSR Manager, reason; on needs a card it
   can charge). Telgoo5 accounts keep Telgoo5's autopay. The plan's autopay discount (card) comes off the price before
   tax for autopay renewals (RenewalPrice::autopays: autopay on, a chargeable card, same plan renewed): the autopay
   charge and the wallet debit at expiry both use it. Not yet: customer receipts.

## Customer receipts and notices (owner, Dec 14 2026)

`App\Notices\Notices`: accounts the BSS runs only (Telgoo5 notifies the customers it runs). Email now; SMS is written and
logged as "waiting" until an SMS provider is set up (owner: email now, SMS later). Each notice is logged per channel in
`customer_notices` with a key (never sent twice) and shows on the profile's History tab.

| Notice | When |
|---|---|
| Payment receipt | a card charge (`CardCharges`) or a payment staff take (Billing > Add a payment) |
| Refund receipt | a refund to the card |
| Renewal reminder | `notices:reminders` daily 10:13, Settings > Customer notifications "days before expiry" (default 3; 0 = off); says whether autopay, the balance, or the customer pays; once per line per plan period |
| Renewed | a renewal (or restore) paid from the wallet |
| Autopay card declined | `autopay:run`, once a day |
| Line suspended | a line suspended for an unpaid plan |

Email (owner, Dec 14 2026): **SendGrid**, as the dealer portal (Settings > Integrations > SendGrid: API key with Mail
Send, from address, from name, "Send email", optional test inbox that receives every email). `App\Mail\MailSetup`
switches Laravel to SendGrid's SMTP relay (smtp.sendgrid.net:587, user "apikey") only when it is on with a key and a
real from address; otherwise mail goes to the server log and notices say "not set up yet". The Test reads the key's
permissions (GET /v3/scopes), sends nothing. The from address must be a verified sender / authenticated domain.

SMS (owner, Dec 14 2026): **Twilio** (Settings > Integrations > Twilio: account SID, auth token, sending number or
Messaging Service SID, "Send customer SMS"; Test reads the account, sends nothing) through `App\Sms\Sms`; to +1 and 10
digits (the line's number, else the account phone). Off or not set up: SMS notices stay "waiting" (not sent later: a
late reminder is no use). **PWG SMS**: the owner says PWG has an API to send notifications, but PWG's API document of
10/23/2023 (37 requests) has none (its DeviceSwapNotification is PWG notifying us); `App\Sms\Sms` will route PWG lines
through it once its specification is in.

Settings > Customer notifications: "Send customer emails" (off: logged, not sent). Each account's "Transactional email" /
"Transactional SMS" still applies. Email template: `resources/views/emails/notice.blade.php` (EcoMobile look; no internal names).
