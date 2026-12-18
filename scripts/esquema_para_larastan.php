<?php

// Regenera el esquema que lee Larastan desde la V3: correr tras cada migración nueva.

use App\Support\EsquemaParaElAnalisis;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

file_put_contents(base_path(EsquemaParaElAnalisis::ARCHIVO), EsquemaParaElAnalisis::generar(DB::connection('pgsql_v3')));
echo 'Escrito '.EsquemaParaElAnalisis::ARCHIVO.PHP_EOL;
