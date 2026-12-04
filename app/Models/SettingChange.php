<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SettingChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['key', 'old_value', 'new_value', 'by', 'reason'];

    protected function casts(): array
    {
        return ['old_value' => 'json', 'new_value' => 'json'];
    }
}
