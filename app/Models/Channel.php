<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A system allowed to call the BSS API (dealer portal, My Account, self-activation). */
class Channel extends Model
{
    protected $fillable = ['code', 'name', 'key_id', 'secret', 'allowed_ips', 'active', 'last_used_at'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'secret' => 'encrypted',
            'active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /** True when the key may be used from this IP (no list = any). Accepts single addresses and ranges (CIDR). */
    public function allowsIp(?string $ip): bool
    {
        $list = array_values(array_filter((array) ($this->allowed_ips ?? [])));

        return $list === [] || ($ip !== null && \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $list));
    }
}
