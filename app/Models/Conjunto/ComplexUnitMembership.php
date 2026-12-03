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
 * @property string $confirmation_status
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 */
class ComplexUnitMembership extends Audit
{
    public const RESIDENTE = 'resident';

    public const PENDIENTE = 'pending';

    public const CONFIRMADA = 'confirmed';

    public const RECHAZADA = 'rejected';

    // La API habla en español, como en MySQL (ADR-008 hecho 4).
    public const EN_LA_API = [self::PENDIENTE => 'pendiente', self::CONFIRMADA => 'confirmada', self::RECHAZADA => 'rechazada'];

    protected $table = 'complex_unit_memberships';

    public $timestamps = false;

    protected $fillable = [
        'complex_unit_id', 'user_id', 'role', 'started_at', 'ended_at',
        'confirmation_status', 'reviewed_by', 'reviewed_at',
    ];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime', 'reviewed_at' => 'datetime'];

    /** @return BelongsTo<ComplexUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ComplexUnit::class, 'complex_unit_id');
    }
}
