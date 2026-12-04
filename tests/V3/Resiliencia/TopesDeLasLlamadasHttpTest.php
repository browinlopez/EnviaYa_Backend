<?php

declare(strict_types=1);

// Una llamada sin tope cuelga al trabajador mientras el otro lado no conteste.
function llamadasHttpDelCodigo(): array
{
    $llamadas = [];

    $iterador = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(app_path())
    );

    foreach ($iterador as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $texto = file_get_contents($fichero->getPathname());

        $codigo = '';

        foreach (token_get_all($texto) as $pieza) {
            if (is_array($pieza) && in_array($pieza[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $codigo .= is_array($pieza) ? $pieza[1] : $pieza;
        }

        preg_match_all('/Http::(.*?);/s', $codigo, $coincidencias);

        foreach ($coincidencias[0] as $cadena) {
            // El ensayo de bold:comprobar simula a Bold con Http::fake: eso no sale a la red.
            if (str_starts_with($cadena, 'Http::fake(')) {
                continue;
            }
            $llamadas[] = [
                'fichero' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $fichero->getPathname()),
                'cadena' => $cadena,
            ];
        }
    }

    return $llamadas;
}

it('encuentra las llamadas HTTP que hay, para no pasar en verde sin mirar nada', function () {
    $llamadas = llamadasHttpDelCodigo();

    expect(count($llamadas))->toBeGreaterThanOrEqual(6);

    $ficheros = array_unique(array_column($llamadas, 'fichero'));

    expect(implode(' ', $ficheros))
        ->toContain('BoldService.php')
        ->toContain('PushFirebase.php');
});

it('ninguna llamada HTTP de salida se hace sin timeout', function () {
    $sinTope = [];

    foreach (llamadasHttpDelCodigo() as $l) {
        if (! str_contains($l['cadena'], 'timeout(')) {
            $sinTope[] = $l['fichero'].': '.trim(explode("\n", $l['cadena'])[0]);
        }
    }

    expect($sinTope)->toBe([]);
});

it('ninguna llamada HTTP de salida se hace sin connectTimeout', function () {
    $sinConnect = [];

    foreach (llamadasHttpDelCodigo() as $l) {
        if (! str_contains($l['cadena'], 'connectTimeout(')) {
            $sinConnect[] = $l['fichero'].': '.trim(explode("\n", $l['cadena'])[0]);
        }
    }

    expect($sinConnect)->toBe([]);
});
