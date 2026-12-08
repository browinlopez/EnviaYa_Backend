<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Queries\LibroDeLaPorteria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $visitor_name
 * @property string $kind
 * @property string $status
 * @property-read string $state
 * @property-read string|null $tower
 * @property-read string|null $apartment
 * @property int $residents_notified
 * @property int|null $requested_by
 * @property int|null $answered_by
 * @property Carbon|null $answered_at
 * @property Carbon $expires_at
 * @property-read ComplexUnit|null $unit
 */
class SolicitudDeEntrada extends Model
{
    public const PENDIENTE = 'pendiente';

    public const AUTORIZADA = 'autorizada';

    public const RECHAZADA = 'rechazada';

    public const VENCIDA = 'vencida';

    /** Estado de la API → estado de la V3. */
    public const ESTADOS = [
        self::PENDIENTE => 'pending',
        self::AUTORIZADA => 'approved',
        self::RECHAZADA => 'rejected',
        self::VENCIDA => 'expired',
    ];

    /** Cuánto espera la respuesta: es el tiempo de alguien parado en la portería. */
    public const VIGENCIA_MINUTOS = 5;

    protected $table = 'complex_entry_requests';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'visitor_name', 'kind', 'status',
        'residents_notified', 'requested_by', 'answered_by', 'answered_at', 'expires_at',
    ];

    protected $casts = [
        'answered_at' => 'datetime',
        'expires_at' => 'datetime',
        'residents_notified' => 'integer',
    ];

    public static function estadoV3(string $deLaApi): string
    {
        return self::ESTADOS[$deLaApi];
    }

    public function getStateAttribute(): string
    {
        return (string) (array_search($this->attributes['status'] ?? 'pending', self::ESTADOS, true) ?: self::PENDIENTE);
    }

    public function getKindAttribute(?string $valor): string
    {
        return (string) (array_search($valor, LibroDeLaPorteria::CLASES, true) ?: $valor);
    }

    public function getTowerAttribute(): ?string
    {
        return $this->unit?->tower?->code;
    }

    public function getApartmentAttribute(): ?string
    {
        return $this->unit?->unit_code;
    }

    /** @return BelongsTo<ComplexUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ComplexUnit::class, 'complex_unit_id');
    }

    // Vencer al leer: así no hace falta una tarea que recorra las pendientes.
    public function estadoVigente(): string
    {
        if ($this->state === self::PENDIENTE && $this->expires_at->isPast()) {
            $this->forceFill(['status' => self::estadoV3(self::VENCIDA)])->save();
        }

        return $this->state;
    }
}
