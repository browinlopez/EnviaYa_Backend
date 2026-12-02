<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use App\Support\FiltroDeFechas;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Documento de un domiciliario, con su vigencia (`courier_documents`).
/**
 * @property int $id
 * @property int $courier_id
 * @property string|null $type
 * @property string|null $number
 * @property int|null $media_id
 * @property string|null $notes
 * @property int $status
 * @property Carbon|null $created_at
 * @property-read int $domiciliary_id
 * @property-read int $state
 * @property-read Carbon|null $issued_at
 * @property-read Carbon|null $expires_at
 */
class DomiciliaryDocument extends Model
{
    use NombresDeAntes;

    protected $table = 'courier_documents';

    /** Días antes del vencimiento en que empieza a avisarse. */
    public const AVISO_DIAS = 30;

    /** Los que la ley exige para repartir en moto. Sin ellos no debería rodar. */
    public const OBLIGATORIOS = ['licencia', 'soat', 'tecnomecanica', 'arl', 'eps'];

    // `courier_documents.type` va en inglés; la app y el panel siguen viendo el tipo en español.
    public const TIPOS_V3 = [
        'cedula' => 'identity_document', 'licencia' => 'license', 'soat' => 'soat',
        'tecnomecanica' => 'vehicle_inspection', 'arl' => 'arl', 'eps' => 'eps',
        'examen_medico' => 'medical_exam', 'otro' => 'other',
    ];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'domiciliary_id' => ['courier_id', 'int'],
        'issued_at' => ['issued_date', null],
        'expires_at' => ['expiration_date', null],
        'state' => ['status', 'int'],
    ];

    protected $fillable = [
        'domiciliary_id',
        'type',
        'number',
        'issued_at',
        'expires_at',
        'media_id',
        'notes',
        'state',
    ];

    protected $casts = [
        'courier_id' => 'integer',
        'issued_date' => 'date',
        'expiration_date' => 'date',
        'media_id' => 'integer',
        'status' => 'integer',
    ];

    /**
     * El valor por defecto se repite acá y no solo en la migración.
     *
     * La base pone 1, pero un modelo recién creado sin pasar `state` lo tiene
     * en null hasta que se recargue, y `situacion()` lo leía como archivado:
     * un documento acabado de registrar aparecía fuera de circulación.
     */
    protected $attributes = [
        'status' => 1,
    ];

    /**
     * @param  list<string>|string  $tipos
     * @return ($tipos is string ? string : list<string>)
     */
    public static function enV3(array|string $tipos): array|string
    {
        return is_array($tipos)
            ? array_map(fn (string $t) => self::TIPOS_V3[$t] ?? $t, $tipos)
            : (self::TIPOS_V3[$tipos] ?? $tipos);
    }

    public function getTypeAttribute(?string $valor): ?string
    {
        return $valor === null ? null : (array_flip(self::TIPOS_V3)[$valor] ?? $valor);
    }

    public function setTypeAttribute(?string $valor): void
    {
        $this->attributes['type'] = $valor === null ? null : self::enV3($valor);
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /**
     * En qué situación está el documento hoy.
     *
     * Se calcula y no se guarda: un estado persistido queda obsoleto solo con
     * que pase el tiempo, y habría que recorrer la tabla cada noche para
     * mantenerlo al día. Acá siempre dice la verdad del momento en que se mira.
     */
    public function situacion(): string
    {
        if ((int) $this->state !== 1) {
            return 'archivado';
        }

        if (! $this->expires_at) {
            return 'sin_vencimiento';
        }

        $dias = now()->startOfDay()->diffInDays($this->expires_at, false);

        if ($dias < 0) {
            return 'vencido';
        }

        return $dias <= self::AVISO_DIAS ? 'por_vencer' : 'vigente';
    }

    /** Días que faltan (negativo si ya venció). */
    public function diasRestantes(): ?int
    {
        if (! $this->expires_at) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->expires_at, false);
    }

    /** Vencidos o a punto de vencer: lo que el tablero de SST pone primero. */
    public function scopeRequiereAtencion(Builder $q): Builder
    {
        $q = $q->where($q->qualifyColumn('status'), 1)
            ->whereNotNull($q->qualifyColumn('expiration_date'));

        // Como rango: ver `FiltroDeFechas`. `hasta` incluye el dia entero, que
        // es lo que decia `whereDate(..., '<=', ...)`.
        return FiltroDeFechas::hasta(
            $q, $q->qualifyColumn('expiration_date'), now()->addDays(self::AVISO_DIAS)
        );
    }
}
