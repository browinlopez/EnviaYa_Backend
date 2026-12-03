<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// Quién vive en un apartamento y desde cuándo (ADR-008 §1).
/**
 * @property int $id
 * @property int $complex_unit_id
 * @property int $user_id
 * @property string $role
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 */
class ComplexUnitMembership extends Audit
{
    public const RESIDENTE = 'resident';

    protected $table = 'complex_unit_memberships';

    public $timestamps = false;

    protected $fillable = ['complex_unit_id', 'user_id', 'role', 'started_at', 'ended_at'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return BelongsTo<ComplexUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ComplexUnit::class, 'complex_unit_id');
    }
}
