<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Incidente o accidente durante la operación.
 */
class SafetyIncident extends Model
{
    use NombresDeAntes;

    protected $table = 'safety_incidents';

    public const ABIERTO = 0;

    public const EN_INVESTIGACION = 1;

    public const CERRADO = 2;

    /** El vocabulario completo: lo pide `IncidenteRequest`, que antes
     * escribia `in:0,1,2` a mano. */
    public const ESTADOS = [self::ABIERTO, self::EN_INVESTIGACION, self::CERRADO];

    /**
     * EL VOCABULARIO COMPLETO de la columna `type`.
     *
     * Estaba escrito a mano dentro de `IncidenteRequest` y se quedó sin
     * `extorsion` el día que el SOS lo añadió a la base: llegaba un SOS por
     * extorsión y desde el panel no se podía ni crear ni corregir uno con ese
     * motivo. Una lista escrita en dos sitios acaba siendo dos listas.
     */
    public const TIPOS = [
        'accidente_transito',
        'caida',
        'robo',
        'agresion',
        'extorsion',
        'falla_vehiculo',
        'condicion_insegura',
        'otro',
    ];

    /**
     * Los motivos que el botón de SOS sabe mandar.
     *
     * Es un subconjunto del enum a propósito: el enum completo incluye cosas
     * que sólo tienen sentido escritas con calma desde el panel —«condición
     * insegura», «falla del vehículo»— y la hoja del teléfono no las ofrece.
     * Aceptar aquí todo el vocabulario dejaría que un cliente mandara
     * cualquiera de ellos con gravedad «grave», que es como entra un SOS.
     */
    public const MOTIVOS_SOS = ['robo', 'extorsion', 'accidente_transito', 'otro'];

    // `type` y `severity` van en inglés en la V3; la app y el panel los siguen viendo en español.
    public const TIPOS_V3 = [
        'accidente_transito' => 'traffic_accident', 'caida' => 'fall', 'robo' => 'theft', 'agresion' => 'assault',
        'extorsion' => 'extortion', 'falla_vehiculo' => 'vehicle_failure', 'condicion_insegura' => 'unsafe_condition',
        'otro' => 'other',
    ];

    public const GRAVEDADES_V3 = ['leve' => 'minor', 'moderado' => 'moderate', 'grave' => 'severe'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'domiciliary_id' => ['courier_id', 'int'],
        'order_id' => ['sale_id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = [
        'domiciliary_id',
        'business_id',
        'order_id',
        'occurred_at',
        'type',
        'severity',
        'had_injuries',
        'days_off',
        'location',
        'latitude',
        'longitude',
        'description',
        'actions',
        'state',
        'reported_by',
        'is_sos',
    ];

    protected $casts = [
        'courier_id' => 'integer',
        'business_id' => 'integer',
        'sale_id' => 'integer',
        'occurred_at' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'had_injuries' => 'boolean',
        'days_off' => 'integer',
        'status' => 'integer',
        'closed_at' => 'datetime',
        'reported_by' => 'integer',
        'is_sos' => 'boolean',
        'attended_at' => 'datetime',
        'attended_by' => 'integer',
    ];

    public function getTypeAttribute(?string $valor): ?string
    {
        return $valor === null ? null : (array_flip(self::TIPOS_V3)[$valor] ?? $valor);
    }

    public function setTypeAttribute(?string $valor): void
    {
        $this->attributes['type'] = $valor === null ? null : (self::TIPOS_V3[$valor] ?? $valor);
    }

    public function getSeverityAttribute(?string $valor): ?string
    {
        return $valor === null ? null : (array_flip(self::GRAVEDADES_V3)[$valor] ?? $valor);
    }

    public function setSeverityAttribute(?string $valor): void
    {
        $this->attributes['severity'] = $valor === null ? null : (self::GRAVEDADES_V3[$valor] ?? $valor);
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /**
     * Un incidente no se cierra sin decir qué se hizo.
     *
     * Cerrar sin acciones deja un registro que solo sirve para contar cuántos
     * hubo, y el punto del módulo es que no se repitan.
     */
    public function puedeCerrarse(): bool
    {
        return trim((string) $this->actions) !== '';
    }
}
