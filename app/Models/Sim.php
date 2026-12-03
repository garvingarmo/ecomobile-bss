<?php

namespace App\Models;

use App\Inventory\SimStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sim extends Model
{
    protected $fillable = [
        'iccid', 'supplier', 'network', 'type', 'sim_batch_id', 'sku', 'imsi', 'status', 'activation_code',
        'reservation', 'reserved_for', 'reserved_at', 'used_by', 'used_at', 'note',
    ];

    protected $hidden = ['activation_code', 'reservation'];

    protected function casts(): array
    {
        return [
            'status' => SimStatus::class,
            'activation_code' => 'encrypted',
            'reserved_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(SimBatch::class, 'sim_batch_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SimEvent::class);
    }

    public function isEsim(): bool
    {
        return $this->type === 'esim';
    }
}
