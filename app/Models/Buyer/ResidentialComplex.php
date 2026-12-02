<?php

declare(strict_types=1);

namespace App\Models\Buyer;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property-read int $complex_id
 */
class ResidentialComplex extends Audit
{
    use NombresDeAntes;

    protected $table = 'residential_complexes';

    // Solo la llave y el estado, para las direcciones (3.2); el resto del conjunto pasa en su módulo.
    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'complex_id' => ['id', 'int'],
        'state' => ['status', 'int'],
    ];

    /*
     * Ahora sí lleva `created_at` / `updated_at`.
     *
     * Estaba en `false` porque la tabla no tenía las columnas, y sin ellas no
     * se podía responder desde cuándo existe cada registro — que es la mitad
     * de lo que pregunta cualquier reporte de crecimiento.
     *
     * La base también las rellena por su cuenta (`DEFAULT CURRENT_TIMESTAMP`),
     * porque el proyecto inserta tanto por Eloquent como por el constructor de
     * consultas y sólo uno de los dos caminos pasa por aquí.
     */
    public $timestamps = true;

    /** Horas adentro a partir de las cuales una entrada sin salida es «demorada». */
    public const HORAS_ALERTA_ADENTRO = 4;

    /**
     * Las horas de alerta de ese conjunto: las suyas o, si no las fijó, las
     * de la plataforma.
     */
    public static function horasDeAlerta(int $complexId): int
    {
        $horas = DB::table('residential_complexes')->where('complex_id', $complexId)->value('horas_alerta_adentro');

        return $horas ? (int) $horas : self::HORAS_ALERTA_ADENTRO;
    }

    protected $fillable = [
        'name',
        'address',
        'state',
        'people_count',
        /*
         * Faltaban las tres primeras y el CRUD del panel no lo notaba porque
         * usa Query Builder. Cualquier `create()` las habría descartado en
         * silencio, que es de los fallos más difíciles de ver.
         */
        'latitude',
        'longitude',
        'municipality_id',
        'towers_count',
        'apartments_per_tower',
    ];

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

    /** @return HasMany<BuyerComplex, $this> */
    public function buyers(): HasMany
    {
        return $this->hasMany(BuyerComplex::class, 'complex_id', 'complex_id');
    }
}
