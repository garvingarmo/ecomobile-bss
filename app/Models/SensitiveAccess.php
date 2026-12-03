<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A record of staff reading a secret (SIM codes, a full aggregator answer): who, when, what, why. */
class SensitiveAccess extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'sensitive_access_log';

    protected $fillable = ['subject_type', 'subject_ref', 'what', 'by', 'reason', 'source'];
}
