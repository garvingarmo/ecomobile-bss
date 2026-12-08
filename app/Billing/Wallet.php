<?php

namespace App\Billing;

use App\Models\Customer;
use App\Models\WalletEntry;
use Illuminate\Support\Facades\DB;

/**
 * The account wallet (docs/accounts-design.md): every payment is a credit; every renewal, activation or plan change a
 * debit. Entries are written under a row lock on the account, so the balance is always the last entry's. A reference
 * (the caller's own) makes a credit or debit happen once: the same reference again returns the first entry.
 */
final class Wallet
{
    public function credit(Customer $c, int $cents, string $type, string $by, string $channel = 'staff', ?string $reference = null,
        ?int $lineId = null, ?string $method = null, ?string $note = null): WalletEntry
    {
        return $this->write($c, 'credit', $cents, $type, $by, $channel, $reference, $lineId, $method, $note);
    }

    /** @throws InsufficientFunds */
    public function debit(Customer $c, int $cents, string $type, string $by, string $channel = 'system', ?string $reference = null,
        ?int $lineId = null, ?string $note = null): WalletEntry
    {
        return $this->write($c, 'debit', $cents, $type, $by, $channel, $reference, $lineId, null, $note);
    }

    public function balance(Customer $c): int
    {
        return (int) Customer::whereKey($c->id)->value('wallet_cents');
    }

    private function write(Customer $c, string $kind, int $cents, string $type, string $by, string $channel, ?string $reference, ?int $lineId, ?string $method, ?string $note): WalletEntry
    {
        if ($cents <= 0) {
            throw new \InvalidArgumentException('The amount must be more than zero.');
        }

        return DB::transaction(function () use ($c, $kind, $cents, $type, $by, $channel, $reference, $lineId, $method, $note) {
            $locked = Customer::whereKey($c->id)->lockForUpdate()->firstOrFail();
            if ($reference !== null && ($done = WalletEntry::where('customer_id', $c->id)->where('reference', $reference)->first())) {
                return $done;
            }
            $balance = (int) $locked->wallet_cents + ($kind === 'credit' ? $cents : -$cents);
            if ($balance < 0) {
                throw new InsufficientFunds((int) $locked->wallet_cents, $cents);
            }
            $entry = WalletEntry::create(['customer_id' => $c->id, 'line_id' => $lineId, 'kind' => $kind, 'type' => $type, 'amount_cents' => $cents,
                'balance_cents' => $balance, 'reference' => $reference, 'channel' => $channel, 'method' => $method,
                'note' => $note ? mb_substr($note, 0, 255) : null, 'by' => mb_substr($by, 0, 150)]);
            $locked->forceFill(['wallet_cents' => $balance])->saveQuietly();
            $c->setRawAttributes(array_merge($c->getAttributes(), ['wallet_cents' => $balance]), true);

            return $entry;
        });
    }
}
