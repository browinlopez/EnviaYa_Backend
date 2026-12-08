<?php

use Dotenv\Dotenv;

// Un marcador de conflicto suelto en .env.example tumbó el CI antes de correr ninguna prueba.
test('el fichero .env.example se parsea con el lector de Laravel', function () {
    $ruta = base_path();

    expect(file_exists($ruta.'/.env.example'))->toBeTrue();

    $variables = Dotenv::createArrayBacked($ruta, '.env.example')->load();

    // Control: un fichero vacío no lanzaría y la prueba pasaría ciega.
    expect(count($variables))->toBeGreaterThanOrEqual(80);
});
