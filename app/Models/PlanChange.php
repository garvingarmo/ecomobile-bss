<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlanChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['plan_id', 'what', 'changes', 'by', 'reason'];

    protected function casts(): array
    {
        return ['changes' => 'array'];
    }
}
