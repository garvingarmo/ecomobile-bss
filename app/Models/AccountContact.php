<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An authorized user on an account (the account holder is the customer itself). */
class AccountContact extends Model
{
    protected $fillable = ['customer_id', 'role', 'first_name', 'last_name', 'phone', 'email', 'sms_opt_in', 'email_opt_in', 'created_by'];

    protected function casts(): array
    {
        return ['sms_opt_in' => 'boolean', 'email_opt_in' => 'boolean'];
    }

    public function name(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
