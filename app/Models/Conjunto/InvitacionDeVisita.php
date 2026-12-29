<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property int $user_id
 * @property string|null $title
 * @property Carbon $visit_date
 * @property string $code_hash
 * @property string $code_encrypted
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property-read ComplexUnit|null $unit
 */
class InvitacionDeVisita extends Model
{
    public const VIGENTE = 'vigente';

    public const PASADA = 'pasada';

    public const ANULADA = 'anulada';

    protected $table = 'complex_visit_invitations';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'user_id', 'title', 'visit_date', 'code_hash', 'code_encrypted', 'cancelled_at',
    ];

    protected $casts = ['visit_date' => 'date', 'cancelled_at' => 'datetime', 'code_encrypted' => 'encrypted'];

    // Quien reciba este modelo en una respuesta no puede llevarse el enlace.
    protected $hidden = ['code_hash', 'code_encrypted'];

    /** @return BelongsTo<ComplexUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ComplexUnit::class, 'complex_unit_id');
    }

    /** @return HasMany<RegistroDeVisita, $this> */
    public function registros(): HasMany
    {
        return $this->hasMany(RegistroDeVisita::class, 'invitation_id');
    }

    public function estado(): string
    {
        return match (true) {
            $this->cancelled_at !== null => self::ANULADA,
            $this->visit_date->toDateString() < now()->toDateString() => self::PASADA,
            default => self::VIGENTE,
        };
    }
}
