<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A billing or shipping address (the service address, also the 911 address, is the customer's own). */
class AccountAddress extends Model
{
    public const KINDS = ['mailing' => 'Mailing address', 'billing' => 'Billing address', 'shipping' => 'Shipping address'];

    protected $fillable = ['customer_id', 'kind', 'address1', 'address2', 'city', 'state', 'zip'];

    public function text(): string
    {
        return implode(', ', array_filter([$this->address1, $this->address2, $this->city, trim($this->state.' '.$this->zip)]));
    }
}
