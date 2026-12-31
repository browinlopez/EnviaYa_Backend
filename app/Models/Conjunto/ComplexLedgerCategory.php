<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Una categoría de gasto o de ingreso. Se desactiva; lo ya anotado la conserva.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $kind
 * @property string $name
 * @property bool $is_active
 */
class ComplexLedgerCategory extends Audit
{
    public const INGRESO = 'ingreso';

    public const GASTO = 'gasto';

    public const TIPOS = [self::INGRESO, self::GASTO];

    // Con las que empieza cada conjunto; después las cambia como quiera.
    public const DE_FABRICA = [
        self::GASTO => ['Vigilancia', 'Aseo', 'Servicios públicos', 'Mantenimiento', 'Ascensores', 'Jardinería', 'Seguros', 'Administración', 'Otros gastos'],
        self::INGRESO => ['Alquiler de zonas comunes', 'Parqueaderos', 'Intereses', 'Otros ingresos'],
    ];

    protected $table = 'complex_ledger_categories';

    protected $fillable = ['complex_id', 'kind', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
