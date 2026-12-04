<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A carrier the BSS connects to (docs/carrier-structure.md). Secrets are never stored here. */
class Carrier extends Model
{
    public const STATUSES = ['planned', 'onboarding', 'sandbox', 'live', 'paused', 'retired'];

    public const DEFAULT_SETTINGS = [
        'query_timeout' => 20,        // seconds
        'change_timeout' => 60,
        'query_retries' => 1,
        'rate_per_second' => 5,       // stay under the carrier's limit (PWG / BlueConnects allow 8)
        'breaker_failures' => 5,      // failures in a row before the carrier is marked down
        'breaker_retry_seconds' => 60,
        'port_in_cancel_days' => 30,  // owner, Dec 3 2026
        // New lines (owner, Dec 4 2026): the carrier's plan a new line waits on until its first top-up (PWG: 999).
        'activation_plan' => '',      // the carrier's plan code; empty = activate on the line's plan directly
        // Suspension (decision 33): the carrier's suspend plan (PWG: 888) and what goes with it.
        'suspend_plan' => '',         // the carrier's plan code; empty = lines on this carrier are not suspended by plan change
        'suspend_hotline' => 0,       // 1 = also send a hotline after the plan change (0: the suspend plan hotlines the line)
        'suspend_moves_code' => 0,    // 1 = move the code to the suspend plan's code while suspended (needs PWG's yes on a same-week move back)
        'restore_remove_hotline' => 1,// 1 = remove the hotline on return
        'hotline_number' => '',       // where a hotlined line's calls go (customer care)
    ];

    /** Settings that are text, not whole numbers. */
    public const TEXT_SETTINGS = ['activation_plan', 'suspend_plan', 'hotline_number'];

    /** How each setting is named on the staff site. */
    public const SETTING_LABELS = [
        'query_timeout' => ['Lookup timeout', 'seconds'],
        'change_timeout' => ['Change timeout', 'seconds'],
        'query_retries' => ['Lookup retries', 'times'],
        'rate_per_second' => ['Requests per second', 'at most'],
        'breaker_failures' => ['Failures before "down"', 'in a row'],
        'breaker_retry_seconds' => ['Retry a down carrier after', 'seconds'],
        'port_in_cancel_days' => ['Cancel an open port-in after', 'days'],
        'activation_plan' => ['Activation plan', 'the carrier\'s plan code new lines wait on until paid (PWG: 999); empty = off'],
        'suspend_plan' => ['Suspend plan', 'the carrier\'s plan code (PWG: 888); empty = off'],
        'suspend_hotline' => ['Also hotline on suspend', '1 = yes, 0 = the suspend plan does it'],
        'suspend_moves_code' => ['Move to suspend plan\'s code', '1 = yes (only once the carrier allows a same-week move back)'],
        'restore_remove_hotline' => ['Remove hotline on return', '1 = yes'],
        'hotline_number' => ['Hotline number', 'customer care, 10 digits'],
    ];

    protected $fillable = ['code', 'name', 'kind', 'networks', 'handled_by', 'status', 'environment', 'settings',
        'contacts', 'notes', 'go_live_on'];

    protected function casts(): array
    {
        return [
            'networks' => 'array',
            'settings' => 'array',
            'contacts' => 'array',
            'go_live_on' => 'date',
            'circuit_opened_at' => 'datetime',
            'last_ok_at' => 'datetime',
        ];
    }

    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? self::DEFAULT_SETTINGS[$key] ?? null;
    }

    /** Requests are sent only while the carrier is live or in sandbox, and its API is not marked down. */
    public function sending(): bool
    {
        return in_array($this->status, ['live', 'sandbox'], true) && $this->circuit === 'closed';
    }

    public function waitReason(): ?string
    {
        return match (true) {
            ! in_array($this->status, ['live', 'sandbox'], true) => "carrier {$this->status}",
            $this->circuit !== 'closed' => 'carrier down',
            default => null,
        };
    }

    public function environments(): HasMany
    {
        return $this->hasMany(CarrierEnvironment::class);
    }

    public function functions(): HasMany
    {
        return $this->hasMany(CarrierFunction::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(CarrierPlan::class);
    }

    public function features(): HasMany
    {
        return $this->hasMany(CarrierFeature::class);
    }

    public function billingCodes(): HasMany
    {
        return $this->hasMany(CarrierBillingCode::class);
    }
}
