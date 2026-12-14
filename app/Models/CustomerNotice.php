<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A receipt or notice sent to a customer (App\Notices\Notices). */
class CustomerNotice extends Model
{
    public const EVENTS = ['payment' => 'Payment receipt', 'refund' => 'Refund receipt', 'reminder' => 'Renewal reminder', 'renewed' => 'Renewed',
        'autopay_failed' => 'Autopay card declined', 'suspended' => 'Line suspended'];

    protected $fillable = ['customer_id', 'line_id', 'event', 'channel', 'key', 'to', 'subject', 'body', 'status', 'reason'];
}
