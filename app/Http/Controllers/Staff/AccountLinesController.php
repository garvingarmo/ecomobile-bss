<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\Line;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lines on a family / multi-line account (owner, Dec 10 2026), CSR Manager: move an existing line onto this account, or
 * take one off (to its own new account or onto another account). This is the BSS's account; Telgoo5 has no API to join or
 * split a family, so for lines it runs the family plan is changed in Telgoo5's own screens (the profile says so).
 * A new line on the account is an activation: Add a line.
 */
class AccountLinesController
{
    public function moveIn(Request $request, Customer $customer): RedirectResponse
    {
        $this->verified($request, $customer);
        $request->merge(['number' => preg_replace('/\D/', '', (string) $request->input('number'))]);
        $d = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'reason' => ['required', 'string', 'min:3', 'max:200']],
            ['number.regex' => 'Enter the 10-digit number of the line to move here.']);
        $line = Line::where('msisdn', $d['number'])->first();
        if ($line === null) {
            return $this->back($customer)->withErrors(['family' => 'No line in the BSS with that number. Search it under Customers first (a Telgoo5 customer is loaded when searched).']);
        }
        if ($line->customer_id === $customer->id) {
            return $this->back($customer)->withErrors(['family' => 'That line is already on this account.']);
        }
        $this->move($line, $customer, $request, $d['reason']);

        return $this->back($customer, $line)->with('ok', $line->number().' is now on this account.'.($line->byTelgoo5() ? ' Change the family plan in Telgoo5\'s screens too (no API for it).' : ''));
    }

    public function moveOut(Request $request, Customer $customer, Line $line): RedirectResponse
    {
        abort_unless($line->customer_id === $customer->id, 404);
        $this->verified($request, $customer);
        $d = $request->validate(['to' => ['required', 'in:new,account'], 'account' => ['nullable', 'required_if:to,account', 'string', 'max:20'],
            'reason' => ['required', 'string', 'min:3', 'max:200']], ['account.required_if' => 'Enter the account number or a phone number on the account to move it to.']);
        if ($customer->lines()->count() < 2) {
            return $this->back($customer)->withErrors(['family' => 'This is the account\'s only line.']);
        }
        if ($d['to'] === 'account') {
            $q = (string) $d['account'];
            $digits = preg_replace('/\D/', '', $q);
            $to = strlen($digits) === 10 ? Line::where('msisdn', $digits)->first()?->customer
                : (($acct = Customer::accountQuery($q)) ? Customer::where('account_number', $acct)->first() : null);
            if ($to === null || $to->id === $customer->id) {
                return $this->back($customer, $line)->withErrors(['family' => 'No other account found for '.$q.'.']);
            }
        } else {
            // its own account: the holder's details are copied to start from (edit them on the new account)
            $to = Customer::create($customer->only(['first_name', 'last_name', 'phone', 'email', 'address1', 'address2', 'city', 'state', 'zip', 'language', 'type', 'business_name'])
                + ['pin' => \App\Customers\CustomerForm::generatePin(), 'status' => 'active', 'managed_by' => $line->byTelgoo5() ? 'telgoo5' : 'bss',
                    't5_enrollment_id' => $line->t5_enrollment_id, 'created_by' => mb_substr($this->by($request), 0, 150)]);
        }
        $this->move($line, $to, $request, $d['reason']);

        return redirect()->route('staff.customers.show', ['customer' => $customer->id, 'tab' => 'lines'])
            ->with('ok', $line->number().' moved to account '.$to->fresh()->account_number.($d['to'] === 'new' ? ' (new: check its holder details)' : '').'.'
                .($line->byTelgoo5() ? ' Change the family plan in Telgoo5\'s screens too (no API for it).' : ''));
    }

    private function move(Line $line, Customer $to, Request $request, string $reason): void
    {
        DB::transaction(function () use ($line, $to, $request, $reason) {
            $from = $line->customer;
            $line->update(['customer_id' => $to->id]);
            $line->events()->create(['event' => 'account_changed', 'summary' => 'Moved from account '.$from?->account_number.' to '.$to->fresh()->account_number.' ('.$reason.')',
                'by' => $this->by($request)]);
            if ($from && ! $from->lines()->exists()) {
                $from->update(['status' => 'closed']);
            }
            if ($to->status === 'closed') {
                $to->update(['status' => 'active']);
            }
        });
    }

    private function verified(Request $request, Customer $customer): void
    {
        abort_unless(CallerVerification::current($customer, $request->user()) !== null, 403, 'Verify the caller first.');
    }

    private function back(Customer $customer, ?Line $line = null): RedirectResponse
    {
        return redirect()->route('staff.customers.show', array_filter(['customer' => $customer->id, 'tab' => 'lines', 'line' => $line?->id]));
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
