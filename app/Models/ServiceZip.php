<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The service area: a ZIP must be here and active before a line can be activated in it. */
class ServiceZip extends Model
{
    protected $primaryKey = 'zip';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['zip', 'city', 'state', 'county', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
