<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property bool $from_admin
 * @property string $body
 * @property Carbon $created_at
 */
class ComplexIncidentMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'complex_incident_messages';

    protected $fillable = ['incident_id', 'user_id', 'from_admin', 'body'];

    protected $casts = ['from_admin' => 'boolean'];
}
