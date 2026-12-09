<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderLine extends Model
{
    public const LABELS = ['pending' => 'Pending', 'active' => 'Active', 'waiting' => 'Waiting', 'port_pending' => 'Porting',
        'checking' => 'Checking', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];

    protected $fillable = ['order_id', 'line_no', 'carrier_id', 'plan_id', 'retail_cents', 'is_esim', 'iccid', 'imei', 'is_port', 'port_number',
        'lock_key', 'wifi_calling', 'status', 'line_id', 'msisdn', 'message', 'checks', 'next_check_at', 'alerted_at',
        't5_enrollment_id', 't5_funded_at', 't5_topup_tries', 't5_esim_tries', 't5_tried_at'];

    protected function casts(): array
    {
        return ['is_esim' => 'boolean', 'is_port' => 'boolean', 'wifi_calling' => 'boolean', 'next_check_at' => 'datetime', 'alerted_at' => 'datetime',
            't5_funded_at' => 'datetime', 't5_tried_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }
}
