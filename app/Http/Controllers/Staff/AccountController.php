<?php

namespace App\Http\Controllers\Staff;

use App\Billing\InsufficientFunds;
use App\Billing\Wallet;
use App\Customers\CustomerForm;
use App\Models\AccountAddress;
use App\Models\AccountContact;
use App\Models\Customer;
use App\Models\SensitiveAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Account structure on the customer page (docs/accounts-design.md, step 1): wallet, details, contacts, addresses. */
class AccountController
{
    /** A payment into the account wallet (staff took it: cash, card at the store, other). */
    public function payment(Request $request, Customer $customer, Wallet $wallet): RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:5000'], 'method' => ['required', Rule::in(['cash', 'card', 'other'])],
            'note' => ['nullable', 'string', 'max:200']]);
        $cents = (int) round($d['amount'] * 100);
        $entry = $wallet->credit($customer, $cents, 'payment', $this->by($request), 'staff', null, null, $d['method'], $d['note'] ?? null);
        app(\App\Notices\Notices::class)->payment($customer, $cents, ['cash' => 'Cash', 'card' => 'Card at the store', 'other' => 'Other'][$d['method']], 'wallet-'.$entry->id);

        return back()->with('ok', 'Payment of $'.number_format($cents / 100, 2).' added. Wallet: $'.number_format($customer->fresh()->wallet_cents / 100, 2).'.');
    }

    /** BSS autopay on or off (accounts the BSS runs; owner, Dec 14 2026): on needs a card autopay can charge. */
    public function autopay(Request $request, Customer $customer): RedirectResponse
    {
        abort_if($customer->managed_by === 'telgoo5', 404);
        abort_unless(\App\Models\CallerVerification::current($customer, $request->user()) !== null, 403, 'Verify the caller first.');
        $d = $request->validate(['on' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $card = \App\Billing\Autopay::card($customer);
        if ($d['on'] && $card === null) {
            return back()->withErrors(['autopay' => 'Autopay needs a card it can charge: add a card, make it the main card, and switch its processor\'s card payments on (Settings > Integrations).']);
        }
        $customer->update(['autopay' => (bool) $d['on']]);
        \App\Models\CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $this->by($request),
            'body' => 'Autopay '.($d['on'] ? 'turned on (card '.$card->label().')' : 'turned off').': '.$d['reason'].'.']);

        return back()->with('ok', $d['on'] ? 'Autopay is on: '.$card->label().' is charged before each renewal for what the wallet is short of.' : 'Autopay is off.');
    }

    /** A correction (admin): credit or debit with a reason. */
    public function adjust(Request $request, Customer $customer, Wallet $wallet): RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:5000'], 'direction' => ['required', Rule::in(['credit', 'debit'])],
            'reason' => ['required', 'string', 'min:5', 'max:200']]);
        $cents = (int) round($d['amount'] * 100);
        try {
            $d['direction'] === 'credit'
                ? $wallet->credit($customer, $cents, 'adjustment', $this->by($request), 'staff', null, null, null, $d['reason'])
                : $wallet->debit($customer, $cents, 'adjustment', $this->by($request), 'staff', null, null, $d['reason']);
        } catch (InsufficientFunds $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('ok', 'Adjustment saved. Wallet: $'.number_format($customer->fresh()->wallet_cents / 100, 2).'.');
    }

    public function details(Request $request, Customer $customer): RedirectResponse
    {
        $d = $request->validate(['type' => ['required', Rule::in(array_keys(Customer::TYPES))], 'business_name' => ['nullable', 'required_if:type,business', 'string', 'max:120'],
            'language' => ['required', Rule::in(['en', 'es'])], 'dealer_ref' => ['nullable', 'string', 'max:40'], 'store_ref' => ['nullable', 'string', 'max:40'],
            'port_out_pin' => ['nullable', 'regex:/^\d{4,10}$/']], ['port_out_pin.regex' => 'The port-out PIN is 4 to 10 digits.', 'business_name.required_if' => 'Enter the business name.']);
        $pin = $d['port_out_pin'] ?? null;
        unset($d['port_out_pin']);
        $customer->update($d + ($pin ? ['port_out_pin' => $pin] : []));

        return back()->with('ok', 'Account details saved.'.($pin ? ' New port-out PIN set.' : ''));
    }

    /** Show the port-out PIN (to read to the customer who is leaving): logged with the reason. */
    public function portOutPin(Request $request, Customer $customer): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        if (! $customer->port_out_pin) {
            return back()->withErrors(['port_out_pin' => 'No port-out PIN set on this account.']);
        }
        SensitiveAccess::create(['subject_type' => 'customer', 'subject_ref' => $customer->account_number ?? 'customer-'.$customer->id, 'what' => 'port_out_pin',
            'by' => mb_substr($this->by($request), 0, 100), 'reason' => $d['reason'], 'source' => 'bss']);

        return back()->with('port_out_pin', $customer->port_out_pin);
    }

    public function addContact(Request $request, Customer $customer): RedirectResponse
    {
        $request->merge(['phone' => preg_replace('/\D/', '', (string) $request->input('phone')) ?: null]);
        $d = $request->validate(['first_name' => ['required', 'string', 'max:60'], 'last_name' => ['required', 'string', 'max:60'],
            'phone' => ['nullable', 'regex:/^\d{10}$/'], 'email' => ['nullable', 'email', 'max:150'],
            'sms_opt_in' => ['boolean'], 'email_opt_in' => ['boolean']], ['phone.regex' => 'Enter a 10-digit phone number.']);
        $customer->contacts()->create($d + ['role' => 'authorized', 'created_by' => mb_substr($this->by($request), 0, 150)]);

        return back()->with('ok', 'Authorized user added.');
    }

    public function removeContact(Customer $customer, AccountContact $contact): RedirectResponse
    {
        abort_unless($contact->customer_id === $customer->id, 404);
        $contact->delete();

        return back()->with('ok', 'Authorized user removed.');
    }

    public function saveAddress(Request $request, Customer $customer, string $kind): RedirectResponse
    {
        abort_unless(isset(AccountAddress::KINDS[$kind]), 404);
        $request->merge(['zip' => preg_replace('/\D/', '', (string) $request->input('zip')), 'state' => strtoupper((string) $request->input('state'))]);
        $d = $request->validate(['address1' => ['required', 'string', 'max:100'], 'address2' => ['nullable', 'string', 'max:100'], 'city' => ['required', 'string', 'max:60'],
            'state' => ['required', Rule::in(CustomerForm::STATES)], 'zip' => ['required', 'regex:/^\d{5}$/']], ['zip.regex' => 'Enter a 5-digit ZIP code.']);
        $d = CustomerForm::usps($d, $request->boolean('address_as_entered'));
        $customer->addresses()->updateOrCreate(['kind' => $kind], $d);

        return back()->with('ok', AccountAddress::KINDS[$kind].' saved.'.(CustomerForm::$uspsNote ? ' '.CustomerForm::$uspsNote : ''));
    }

    /**
     * The physical address (also the 911 address), changed from the Addresses box (owner, Dec 14 2026: it sat there with
     * no way to change it). Lines without their own E911 address use it; the carrier is not told here.
     */
    public function savePhysical(Request $request, Customer $customer): RedirectResponse
    {
        $request->merge(['zip' => preg_replace('/\D/', '', (string) $request->input('zip')), 'state' => strtoupper((string) $request->input('state'))]);
        $d = $request->validate(['address1' => ['required', 'string', 'max:100'], 'address2' => ['nullable', 'string', 'max:100'], 'city' => ['required', 'string', 'max:60'],
            'state' => ['required', Rule::in(CustomerForm::STATES)], 'zip' => ['required', 'regex:/^\d{5}$/']], ['zip.regex' => 'Enter a 5-digit ZIP code.']);
        $d = CustomerForm::usps($d, $request->boolean('address_as_entered'));
        $old = $customer->address();
        $customer->update(['address1' => $d['address1'], 'address2' => $d['address2'] ?? null, 'city' => $d['city'], 'state' => $d['state'], 'zip' => $d['zip']]);
        \App\Models\CustomerNote::create(['customer_id' => $customer->id, 'type' => 'general', 'by' => mb_substr($this->by($request), 0, 150),
            'body' => mb_substr('Physical (911) address changed from "'.($old ?? 'not set').'" to "'.$customer->address().'".', 0, 1000)]);
        $wfc = $customer->lines()->where('wifi_calling', 'on')->whereNull('e911')->count();

        return back()->with('ok', 'Physical (911) address saved: '.$customer->address().'.'.(CustomerForm::$uspsNote ? ' '.CustomerForm::$uspsNote : '')
            .($wfc ? ' '.$wfc.' line(s) have Wi-Fi Calling on with this address at the carrier: update it there (Lines → Wi-Fi Calling → Update the E911 address).' : ''));
    }

    public function removeAddress(Customer $customer, string $kind): RedirectResponse
    {
        $customer->addresses()->where('kind', $kind)->delete();

        return back()->with('ok', (AccountAddress::KINDS[$kind] ?? 'Address').' removed.');
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
