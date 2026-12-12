<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNote;
use App\Payments\PayflowCards;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** A customer's cards (docs/payments.md): added through Payflow's secure form, kept as tokens; main card; removed. */
class CardController
{
    public function create(Request $request, Customer $customer, PayflowCards $cards): View|RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $s = $cards->start($customer, $request->user()->id, $this->by($request));
        if (! $s['ok']) {
            return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->withErrors(['card' => $s['message']]);
        }
        // this page's form posts to Payflow, not to the BSS (SecurityHeaders reads this)
        $request->attributes->set('csp.form-action', parse_url($s['url'], PHP_URL_SCHEME).'://'.parse_url($s['url'], PHP_URL_HOST));

        return view('staff.customers.card-new', ['customer' => $customer, 'form' => $s, 'mode' => config('services.payflow.mode') === 'live' ? 'live' : 'test']);
    }

    /** Payflow sends the browser back here (no staff session: a cross-site post). The outcome is confirmed with Payflow. */
    public function payflowReturn(Request $request, PayflowCards $cards): RedirectResponse
    {
        $answer = array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 200) : '', $request->only(['RESULT', 'RESPMSG', 'PNREF', 'SECURETOKENID', 'ACCT', 'EXPDATE',
            'CARDTYPE', 'AVSZIP', 'CVV2MATCH', 'BILLTOFIRSTNAME', 'BILLTOLASTNAME', 'BILLTOZIP']));
        $cards->finish($answer);

        return redirect()->route('staff.cards.done', ['id' => preg_replace('/[^a-z0-9]/', '', (string) ($answer['SECURETOKENID'] ?? '')) ?: 'none']);
    }

    /** Back on the staff session: the outcome of the card form. */
    public function done(Request $request, string $id): RedirectResponse
    {
        $o = Cache::get('payflow-card-done:'.$id);
        if (! $o || (int) $o['user_id'] !== (int) $request->user()->id) {
            return redirect()->route('staff.customers')->withErrors(['card' => 'The card form\'s answer was not found (expired, or opened by someone else). Check the customer\'s Billing tab.']);
        }

        return redirect()->route('staff.customers.show', [$o['customer_id'], 'tab' => 'billing'])->with($o['ok'] ? 'ok' : 'warn', $o['message']);
    }

    public function primary(Request $request, Customer $customer, CustomerCard $card): RedirectResponse
    {
        $this->mine($customer, $card);
        $this->mustBeVerified($request, $customer);
        DB::transaction(function () use ($customer, $card) {
            CustomerCard::where('customer_id', $customer->id)->update(['is_primary' => false]);
            $card->update(['is_primary' => true]);
        });
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Main card: '.$card->label().'.', 'by' => $this->by($request)]);

        return back()->with('ok', $card->label().' is now the main card.');
    }

    public function remove(Request $request, Customer $customer, CustomerCard $card): RedirectResponse
    {
        $this->mine($customer, $card);
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $card->update(['status' => 'removed', 'is_primary' => false, 'removed_at' => now(), 'removed_by' => $this->by($request)]);
        if ($next = CustomerCard::where('customer_id', $customer->id)->where('status', 'active')->latest('id')->first()) {
            if (! CustomerCard::where('customer_id', $customer->id)->where('status', 'active')->where('is_primary', true)->exists()) {
                $next->update(['is_primary' => true]);
            }
        }
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Card removed: '.$card->label().' ('.$d['reason'].').', 'by' => $this->by($request)]);

        return back()->with('ok', $card->label().' removed.');
    }

    private function mine(Customer $customer, CustomerCard $card): void
    {
        abort_unless($card->customer_id === $customer->id && $card->status === 'active', 404);
    }

    private function mustBeVerified(Request $request, Customer $customer): void
    {
        abort_unless(CallerVerification::current($customer, $request->user()) !== null, 403, 'Verify the caller first.');
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
