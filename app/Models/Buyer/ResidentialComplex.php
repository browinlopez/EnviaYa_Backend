<?php

declare(strict_types=1);

namespace App\Models\Buyer;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Conjunto\ComplexUnit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property-read int $complex_id
 * @property string $name
 * @property string|null $address
 * @property string|null $photo
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $municipality_id
 * @property int|null $towers_count
 * @property int|null $apartments_per_tower
 * @property int $people_count
 * @property-read string|null $nit
 * @property-read bool $require_authorization
 * @property-read int|null $horas_alerta_adentro
 * @property-read int|null $minutos_alerta_domiciliario
 */
class ResidentialComplex extends Audit
{
    use NombresDeAntes;

    protected $table = 'residential_complexes';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'complex_id' => ['id', 'int'],
        'state' => ['status', 'int'],
        'nit' => ['tax_id', null],
        'require_authorization' => ['requires_authorization', 'boolean'],
        'horas_alerta_adentro' => ['inside_alert_hours', 'int'],
        'minutos_alerta_domiciliario' => ['courier_alert_minutes', 'int'],
    ];

    /** Columna de MySQL que la API y los formularios siguen usando → columna de la V3. */
    public const COLUMNAS_V3 = [
        'state' => 'status',
        'nit' => 'tax_id',
        'require_authorization' => 'requires_authorization',
        'horas_alerta_adentro' => 'inside_alert_hours',
        'minutos_alerta_domiciliario' => 'courier_alert_minutes',
    ];

    public $timestamps = true;

    // Una visita se queda: a las 4 horas sin salida ya es «demorada».
    public const HORAS_ALERTA_ADENTRO = 4;

    // Quien trae un pedido entra y sale; a los 10 minutos ya hay que ir a mirar.
    public const MINUTOS_ALERTA_DOMICILIARIO = 10;

    // El de otra app también es un domiciliario: entrega y se va.
    public const CLASES_DE_DOMICILIARIO = ['domiciliario', 'domicilio_externo'];

    protected $fillable = [
        'name',
        'address',
        'state',
        'people_count',
        'latitude',
        'longitude',
        'municipality_id',
        'towers_count',
        'apartments_per_tower',
    ];

    protected $casts = ['requires_authorization' => 'boolean'];

    // Los formularios siguen mandando los nombres de MySQL.
    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public static function columnasV3(array $datos): array
    {
        $fila = [];
        foreach ($datos as $clave => $valor) {
            $fila[self::COLUMNAS_V3[$clave] ?? $clave] = $valor;
        }

        return $fila;
    }

    /** @return array{domiciliario: int, visita: int} */
    public static function umbralesDeAlerta(int $complexId): array
    {
        $fila = DB::table('residential_complexes')->where('id', $complexId)
            ->first(['inside_alert_hours', 'courier_alert_minutes']);

        return [
            'domiciliario' => ($fila->courier_alert_minutes ?? null)
                ? (int) $fila->courier_alert_minutes : self::MINUTOS_ALERTA_DOMICILIARIO,
            'visita' => (($fila->inside_alert_hours ?? null) ? (int) $fila->inside_alert_hours : self::HORAS_ALERTA_ADENTRO) * 60,
        ];
    }

    /** @param  array{domiciliario: int, visita: int}  $umbrales */
    public static function minutosDeAlerta(array $umbrales, ?string $clase): int
    {
        return in_array($clase, self::CLASES_DE_DOMICILIARIO, true) ? $umbrales['domiciliario'] : $umbrales['visita'];
    }

    // Solo torres numéricas: «Torre A» no se puede comparar y un «301» real es válido.
    public function torreValida(?string $torre): bool
    {
        $t = trim((string) $torre);
        $cuantas = (int) ($this->towers_count ?? 0);

        if ($t === '' || $cuantas <= 0 || ! ctype_digit($t)) {
            return true;
        }

        return (int) $t >= 1 && (int) $t <= $cuantas;
    }

    /** @return HasMany<ComplexUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(ComplexUnit::class, 'complex_id');
    }
}
