<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Neutral;
use App\Billing\RenewalPrice;
use App\Models\Customer;
use App\Models\Line;
use Illuminate\Http\JsonResponse;

/** An account and its lines (multi-line), with the wallet balance and each line's next renewal amount. */
class AccountController
{
    public function show(string $account, RenewalPrice $price): JsonResponse
    {
        $c = Customer::where('account_number', Customer::accountQuery($account) ?? '-')->first();   // digits; the old EM form still found
        if ($c === null) {
            return Neutral::error('not_found', 'No such account.', [], 404);
        }

        return response()->json(['account' => ['account' => $c->account_number, 'status' => $c->status, 'type' => $c->type ?? 'individual',
            'name' => $c->name(), 'business_name' => $c->business_name, 'wallet_cents' => (int) $c->wallet_cents, 'autopay' => (bool) $c->autopay,
            'lines' => $c->liveLines()->get()->map(fn (Line $l) => Neutral::line($l) + ['renewal_cents' => $price->forLine($l)['total']])->values()->all()]]);
    }
}
