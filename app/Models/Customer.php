<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer account: the account holder and their lines. The PIN is read only on purpose (logged). */
class Customer extends Model
{
    protected $fillable = ['account_number', 'first_name', 'last_name', 'phone', 'email', 'address1', 'address2', 'city', 'state', 'zip',
        'pin', 'status', 'created_by'];

    protected $hidden = ['pin'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['pin' => 'encrypted'];
    }

    protected static function booted(): void
    {
        // EM + 7 digits from the row number (EM1000001, ...), given when the account becomes active: an account is only
        // finalized once its first line is activated (owner, Dec 4 2026).
        static::saved(function (Customer $c) {
            if ($c->account_number === null && $c->status === 'active') {
                $c->forceFill(['account_number' => 'EM'.(1_000_000 + $c->id)])->saveQuietly();
            }
        });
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
