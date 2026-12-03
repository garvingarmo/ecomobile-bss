<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SimEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['sim_id', 'from_status', 'to_status', 'reason', 'reference', 'actor'];
}
