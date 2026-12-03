<?php

declare(strict_types=1);

namespace App\Models\Negocio;

use App\Models\Concerns\NombresDeAntes;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Un gasto del negocio (luz, arriendo…) en `business_expenses`; la app lo sigue leyendo en español.
/**
 * @property int $id
 * @property int $business_id
 * @property string $type
 * @property string $name
 * @property string $amount
 * @property string $frequency
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property-read int $gasto_id
 * @property-read int $busines_id
 * @property-read string $nombre
 * @property-read string $monto
 * @property-read Carbon $desde
 * @property-read Carbon|null $hasta
 * @property-read string $tipo
 * @property-read string $frecuencia
 */
class GastoDelNegocio extends Model
{
    use NombresDeAntes;

    public const MENSUAL = 'mensual';

    public const UNA_VEZ = 'una_vez';

    /** Los tipos que ofrece la app, con su nombre por defecto. */
    public const TIPOS = [
        'luz' => 'Luz',
        'agua' => 'Agua',
        'gas' => 'Gas',
        'arriendo' => 'Arriendo',
        'internet' => 'Internet y teléfono',
        'empleados' => 'Empleados',
        'transporte' => 'Transporte',
        'otro' => 'Otro gasto',
    ];

    // La V3 guarda el vocabulario en inglés; la API sigue diciendo el de la app.
    public const TIPOS_EN_V3 = [
        'luz' => 'electricity', 'agua' => 'water', 'gas' => 'gas', 'arriendo' => 'rent',
        'internet' => 'internet', 'empleados' => 'payroll', 'transporte' => 'transport', 'otro' => 'other',
    ];

    public const FRECUENCIAS_EN_V3 = [self::MENSUAL => 'monthly', self::UNA_VEZ => 'one_time'];

    protected $table = 'business_expenses';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'gasto_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'nombre' => ['name', null],
        'monto' => ['amount', null],
        'desde' => ['starts_at', null],
        'hasta' => ['ends_at', null],
    ];

    protected $fillable = ['business_id', 'type', 'name', 'amount', 'frequency', 'starts_at', 'ends_at'];

    protected $casts = [
        'amount' => 'decimal:2',
        'starts_at' => 'date',
        'ends_at' => 'date',
    ];

    public static function tipoEnV3(string $tipo): string
    {
        return self::TIPOS_EN_V3[$tipo] ?? $tipo;
    }

    public static function frecuenciaEnV3(string $frecuencia): string
    {
        return self::FRECUENCIAS_EN_V3[$frecuencia] ?? $frecuencia;
    }

    public function getTipoAttribute(): string
    {
        $tipo = (string) ($this->attributes['type'] ?? '');

        return (string) (array_search($tipo, self::TIPOS_EN_V3, true) ?: $tipo);
    }

    public function getFrecuenciaAttribute(): string
    {
        $frecuencia = (string) ($this->attributes['frequency'] ?? '');

        return (string) (array_search($frecuencia, self::FRECUENCIAS_EN_V3, true) ?: $frecuencia);
    }

    public function esMensual(): bool
    {
        return $this->frecuencia === self::MENSUAL;
    }

    /** @return HasMany<GastoDelMes, $this> */
    public function meses(): HasMany
    {
        return $this->hasMany(GastoDelMes::class, 'expense_id');
    }
}
