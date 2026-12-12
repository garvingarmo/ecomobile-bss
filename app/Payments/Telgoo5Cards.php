<?php

namespace App\Payments;

use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\Line;
use App\Telgoo5\Bridge;

/**
 * Cards of accounts run by Telgoo5 (owner, Dec 12 2026): added, made main and removed through Telgoo5's own functions,
 * never Payflow directly. The BSS card list mirrors Telgoo5's saved_card_list (gateway "telgoo5"; the token is
 * Telgoo5's card ID, plus Telgoo5's gateway tokens when it gives them). Cards sit on the account holder's line.
 */
class Telgoo5Cards
{
    public function __construct(private Bridge $bridge) {}

    public static function applies(Customer $customer): bool
    {
        return $customer->managed_by === 'telgoo5' || $customer->lines()->where('managed_by', 'telgoo5')->exists();
    }

    /** The line Telgoo5 keeps the account's cards and autopay on: the family's main line, else the first line in service. */
    public static function holderLine(Customer $customer): ?Line
    {
        $lines = $customer->lines()->whereNotNull('t5_enrollment_id')->orderBy('id')->get()->filter(fn (Line $l) => $l->byTelgoo5());
        $live = $lines->filter(fn (Line $l) => in_array($l->status, ['active', 'suspended', 'hotlined'], true));

        return $live->first(fn (Line $l) => empty($l->t5_data['family']['main'])) ?? $live->first() ?? $lines->first();
    }

    /** Reads Telgoo5's saved cards into the BSS list; cards Telgoo5 no longer has are marked removed. @return int cards on file */
    public function sync(Customer $customer, string $by = 'telgoo5 card sync'): int
    {
        $line = self::holderLine($customer);
        if ($line === null) {
            return 0;
        }
        $seen = [];
        foreach ($this->bridge->cards((string) $line->t5_enrollment_id) as $c) {
            if ($c['id'] === null) {
                continue;
            }
            $seen[] = $c['id'];
            $card = CustomerCard::firstOrNew(['customer_id' => $customer->id, 'gateway' => 'telgoo5', 't5_card_id' => $c['id']]);
            $card->fill(['token' => $c['id'], 'customer_token' => $c['customer_token'] || $c['payment_token'] ? json_encode(['customer' => $c['customer_token'], 'payment' => $c['payment_token']]) : null,
                'brand' => $c['type'] ? ucfirst(strtolower($c['type'])) : $card->brand, 'last4' => $c['last4'] ?? $card->last4, 'exp_month' => $c['exp_month'], 'exp_year' => $c['exp_year'],
                'is_primary' => $c['primary'], 'status' => 'active', 'removed_at' => null, 'removed_by' => null]);
            if (! $card->exists) {
                $card->added_by = mb_substr($by, 0, 150);
            }
            $card->save();
        }
        CustomerCard::where('customer_id', $customer->id)->where('gateway', 'telgoo5')->where('status', 'active')->whereNotIn('t5_card_id', $seen ?: [''])
            ->update(['status' => 'removed', 'is_primary' => false, 'removed_at' => now(), 'removed_by' => 'not in Telgoo5 any more']);
        $line->forceFill(['t5_data' => ['cards_checked' => now()->toIso8601String()] + (array) $line->fresh()->t5_data])->saveQuietly();

        return count($seen);
    }

    /** Whether Telgoo5's autopay charges this card (by Telgoo5's card ID, else by last 4: the IDs can differ, as the portal found). */
    public static function autopayUses(Customer $customer, CustomerCard $card): bool
    {
        foreach ($customer->lines as $l) {
            $a = (array) ($l->t5_data['autopay'] ?? []);
            if (empty($a['on'])) {
                continue;
            }
            if (! empty($a['card_id']) && (string) $a['card_id'] === (string) $card->t5_card_id) {
                return true;
            }
            $sameIdElsewhere = ! empty($a['card_id']) && CustomerCard::where('customer_id', $customer->id)->where('status', 'active')->where('t5_card_id', (string) $a['card_id'])->exists();
            if (! $sameIdElsewhere && ! empty($a['card']) && $a['card'] === $card->last4) {
                return true;
            }
        }

        return false;
    }
}
