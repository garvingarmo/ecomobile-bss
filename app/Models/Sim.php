<?php

namespace App\Models;

use App\Inventory\SimStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sim extends Model
{
    protected $fillable = [
        'iccid', 'supplier', 'network', 'type', 'sim_batch_id', 'sku', 'imsi', 'pin1', 'puk1', 'pin2', 'puk2', 'status', 'activation_code',
        'reservation', 'reserved_for', 'reserved_at', 'used_by', 'used_at', 'note',
    ];

    /** Secrets: read only on purpose (App\Inventory\SimCodes), never in lists or API answers. */
    protected $hidden = ['activation_code', 'reservation', 'pin1', 'puk1', 'pin2', 'puk2'];

    protected function casts(): array
    {
        return [
            'status' => SimStatus::class,
            'activation_code' => 'encrypted',
            'pin1' => 'encrypted',
            'puk1' => 'encrypted',
            'pin2' => 'encrypted',
            'puk2' => 'encrypted',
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
