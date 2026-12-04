<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Multi-line discount per line once the account has `line_count` lines or more (by line count and by plan). */
class PlanLineDiscount extends Model
{
    protected $fillable = ['plan_id', 'line_count', 'discount_cents'];
}
