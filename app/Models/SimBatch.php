<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SimBatch extends Model
{
    protected $fillable = [
        'supplier', 'network', 'type', 'reference', 'file_name',
        'rows_in_file', 'rows_added', 'rows_skipped', 'imported_by',
    ];

    public function sims(): HasMany
    {
        return $this->hasMany(Sim::class);
    }
}
