<?php

declare(strict_types=1);

// El esquema de Larastan debe ser el de las migraciones; si no, PHPStan revisa columnas viejas.

use App\Support\EsquemaParaElAnalisis;
use Illuminate\Support\Facades\DB;

it('el esquema para el análisis está al día con las migraciones', function () {
    $escrito = (string) file_get_contents(base_path(EsquemaParaElAnalisis::ARCHIVO));

    expect(EsquemaParaElAnalisis::generar(DB::connection('pgsql_v3')))->toBe(
        $escrito,
        'Corre `php scripts/esquema_para_larastan.php` contra una V3 recién migrada y sube el archivo.',
    );
});
