<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Las semillas de antes escriben tablas de MySQL: en la V3 se niegan con un mensaje, no se caen.
abstract class SemillaDeMysql extends Seeder
{
    public const EN_LA_V3 = 'Esta semilla es de la base MySQL y en la V3 no corre. Para la V3: '
        .'`php artisan db:seed` (catálogos de referencia y `v3:cuentas-de-prueba`).';

    /** @param array<string, mixed> $parameters */
    public function __invoke(array $parameters = [])
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            throw new RuntimeException(static::class.': '.self::EN_LA_V3);
        }

        return parent::__invoke($parameters);
    }
}
