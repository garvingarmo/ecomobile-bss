<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member verified the caller on an account (as Maven's CPNI gate): personal details, lines, billing and notes
 * are shown to that staff member for 30 minutes. Every verification, and every look without one, is kept.
 */
class CallerVerification extends Model
{
    public const UPDATED_AT = null;

    public const MINUTES = 30;

    public const METHODS = ['pin' => 'Account PIN', 'photo_id' => 'In person, photo ID', 'skipped' => 'Viewed without verifying'];

    protected $fillable = ['customer_id', 'user_id', 'method', 'detail', 'ip', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The staff member's open verification on this account, if any. */
    public static function current(Customer $customer, User $user): ?self
    {
        return self::where('customer_id', $customer->id)->where('user_id', $user->id)->where('expires_at', '>', now())->latest('id')->first();
    }

    public static function grant(Customer $customer, User $user, string $method, ?string $detail = null, ?string $ip = null): self
    {
        return self::create(['customer_id' => $customer->id, 'user_id' => $user->id, 'method' => $method, 'detail' => $detail,
            'ip' => $ip, 'expires_at' => now()->addMinutes(self::MINUTES)]);
    }
}
