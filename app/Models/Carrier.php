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
    ];

    /** How each setting is named on the staff site. */
    public const SETTING_LABELS = [
        'query_timeout' => ['Lookup timeout', 'seconds'],
        'change_timeout' => ['Change timeout', 'seconds'],
        'query_retries' => ['Lookup retries', 'times'],
        'rate_per_second' => ['Requests per second', 'at most'],
        'breaker_failures' => ['Failures before "down"', 'in a row'],
        'breaker_retry_seconds' => ['Retry a down carrier after', 'seconds'],
        'port_in_cancel_days' => ['Cancel an open port-in after', 'days'],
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
