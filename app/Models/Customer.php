<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer account: the account holder and their lines. The PIN is read only on purpose (logged). */
class Customer extends Model
{
    public const TYPES = ['individual' => 'Individual', 'business' => 'Business'];

    protected $fillable = ['account_number', 'first_name', 'last_name', 'phone', 'email', 'address1', 'address2', 'city', 'state', 'zip',
        'pin', 'status', 'created_by', 'type', 'business_name', 'port_out_pin', 'dealer_ref', 'store_ref', 'language', 'autopay',
        'managed_by', 't5_enrollment_id', 't5_customer_id', 't5_account_number', 'dob',
        'notify_txn_email', 'notify_txn_sms', 'notify_mkt_email', 'notify_mkt_sms'];

    /** Notification settings (owner, Dec 9 2026): transactional = about the account (payments, renewals); marketing = offers. */
    public const NOTIFY = ['notify_txn_email' => 'Transactional email', 'notify_txn_sms' => 'Transactional SMS',
        'notify_mkt_email' => 'Marketing email', 'notify_mkt_sms' => 'Marketing SMS'];

    protected $hidden = ['pin', 'port_out_pin'];

    protected $attributes = ['status' => 'active', 'managed_by' => 'bss'];

    protected function casts(): array
    {
        return ['pin' => 'encrypted', 'port_out_pin' => 'encrypted', 'autopay' => 'boolean', 'wallet_cents' => 'integer', 'dob' => 'date',
            'notify_txn_email' => 'boolean', 'notify_txn_sms' => 'boolean', 'notify_mkt_email' => 'boolean', 'notify_mkt_sms' => 'boolean'];
    }

    protected static function booted(): void
    {
        // 7 digits from the row number (1000001, ...; numbers only, owner Dec 9 2026), given when the account becomes active: an account is only
        // finalized once its first line is activated (owner, Dec 4 2026).
        static::saved(function (Customer $c) {
            if ($c->account_number === null && $c->status === 'active') {
                $c->forceFill(['account_number' => self::numberFor($c->id)])->saveQuietly();
            }
        });
    }

    /** The account number for a row: digits only (owner, Dec 9 2026). */
    public static function numberFor(int $id): string
    {
        return (string) (1_000_000 + $id);
    }

    /** An account number as typed: digits only; the old "EM" form (EM1000001) is still understood. Null if it is not one. */
    public static function accountQuery(string $q): ?string
    {
        $q = strtoupper(preg_replace('/[\s\-]/', '', $q));

        return preg_match('/^(EM)?(\d{4,12})$/', $q, $m) ? $m[2] : null;
    }

    /** The account number, or "pending" before the first line is activated. */
    public function accountLabel(): string
    {
        return $this->account_number ?? 'Pending';
    }

    public function lines(): HasMany
    {
        return $this->hasMany(Line::class)->orderByDesc('id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(AccountContact::class)->orderBy('id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(AccountAddress::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(CustomerNote::class)->latest('id');
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(CallerVerification::class)->latest('id');
    }

    public function walletEntries(): HasMany
    {
        return $this->hasMany(WalletEntry::class)->orderByDesc('id');
    }

    /** Lines that count for the account (multi-line discount, lookups): not failed, not deactivated. */
    public function liveLines()
    {
        return $this->hasMany(Line::class)->whereIn('status', ['activating', 'porting', 'pending_payment', 'active', 'hotlined', 'suspended'])->orderBy('id');
    }

    public function name(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /** "123 Main St, Apt 4, Miami, FL 33101", or null. */
    public function address(): ?string
    {
        $street = implode(', ', array_filter([$this->address1, $this->address2]));
        $place = trim(implode(', ', array_filter([$this->city, trim($this->state.' '.$this->zip)])));

        return $street || $place ? implode(', ', array_filter([$street, $place])) : null;
    }

    /** (555) 123-4567 */
    public function phoneDisplay(): ?string
    {
        return $this->phone && strlen($this->phone) === 10
            ? '('.substr($this->phone, 0, 3).') '.substr($this->phone, 3, 3).'-'.substr($this->phone, 6) : $this->phone;
    }
}
