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
class ComplexCaseMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'complex_case_messages';

    protected $fillable = ['case_id', 'user_id', 'from_admin', 'body'];

    protected $casts = ['from_admin' => 'boolean'];
}
