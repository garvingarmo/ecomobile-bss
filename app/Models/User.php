<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * An EcoMobile staff member who signs in to the BSS staff site. Every sign-in needs the password and a code from an
 * authenticator app (two-factor).
 *
 * Roles: admin (everything), csr (look-ups, SIM codes, inventory and call log read-only), inventory (inventory and SIM
 * look-ups).
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    public const ROLES = ['admin', 'csr_manager', 'csr', 'inventory'];

    public const ROLE_LABELS = ['admin' => 'Admin', 'csr_manager' => 'CSR Manager', 'csr' => 'CSR', 'inventory' => 'Inventory'];

    protected $fillable = ['name', 'email', 'password', 'role', 'active', 'must_change_password', 'action_code'];

    /** A person's own choice for the authenticator code on actions; empty = as their role (Settings → Security). */
    public const ACTION_CODE = ['ask' => 'Always ask', 'skip' => 'Don\'t ask'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function hasRole(string ...$roles): bool
    {
        // admin passes every check; a CSR Manager also passes every CSR check (owner, Dec 9 2026)
        return $this->role === 'admin' || in_array($this->role, $roles, true)
            || ($this->role === 'csr_manager' && in_array('csr', $roles, true));
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }
}
