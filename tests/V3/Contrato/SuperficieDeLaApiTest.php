<?php

use Illuminate\Support\Facades\Route;

// Congela verbo, URI, nombre y middleware de /v1; regenerar: CONGELAR_SUPERFICIE=1 vendor/bin/pest.

function superficieViva(): array
{
    $filas = [];

    foreach (Route::getRoutes() as $ruta) {
        $uri = $ruta->uri();

        if (! str_starts_with($uri, 'v1/')) {
            continue;
        }

        $verbos = array_values(array_diff($ruta->methods(), ['HEAD']));

        // gatherMiddleware() no resta withoutMiddleware(): sin restarlo, una puerta abierta pasaba.
        $middleware = array_values(array_diff(
            $ruta->gatherMiddleware(),
            $ruta->excludedMiddleware()
        ));
        sort($middleware);

        $filas[] = [
            'verbo' => implode('|', $verbos),
            'uri' => $uri,
            'nombre' => $ruta->getName(),
            'middleware' => array_values($middleware),
        ];
    }

    usort($filas, fn ($a, $b) => [$a['uri'], $a['verbo']] <=> [$b['uri'], $b['verbo']]);

    return $filas;
}

function superficieCongelada(): array
{
    $ruta = __DIR__.'/superficie-api.json';

    if (env('CONGELAR_SUPERFICIE')) {
        $viva = superficieViva();
        file_put_contents(
            $ruta,
            json_encode($viva, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'
',
        );

        return $viva;
    }

    return json_decode(file_get_contents($ruta), true, flags: JSON_THROW_ON_ERROR);
}

test('ninguna ruta de la API aparece, desaparece ni cambia de URI', function () {
    $congelada = superficieCongelada();

    $clave = fn (array $f) => $f['verbo'].' '.$f['uri'];

    $antes = array_map($clave, $congelada);
    $ahora = array_map($clave, superficieViva());

    // Dos listas por separado: con cientos de rutas, un diff crudo no dice cuál sobra o falta.
    expect(array_values(array_diff($antes, $ahora)))->toBe([], 'rutas que desaparecieron');
    expect(array_values(array_diff($ahora, $antes)))->toBe([], 'rutas nuevas sin congelar');
});

test('ninguna ruta pierde el middleware que la protege', function () {
    $congelada = superficieCongelada();

    $porClave = [];
    foreach (superficieViva() as $f) {
        $porClave[$f['verbo'].' '.$f['uri']] = $f['middleware'];
    }

    $perdidos = [];

    foreach ($congelada as $f) {
        $clave = $f['verbo'].' '.$f['uri'];

        // Que haya desaparecido lo dice la prueba de arriba; acá no se repite.
        if (! isset($porClave[$clave])) {
            continue;
        }

        $falta = array_diff($f['middleware'], $porClave[$clave]);

        if ($falta !== []) {
            $perdidos[] = $clave.' → le falta '.implode(', ', $falta);
        }
    }

    expect($perdidos)->toBe([]);
});

test('ninguna ruta pierde su nombre', function () {
    // route() usa los nombres; perderlos en una mudanza rompe llamadas que no fallan al compilar.
    $congelada = superficieCongelada();

    $porClave = [];
    foreach (superficieViva() as $f) {
        $porClave[$f['verbo'].' '.$f['uri']] = $f['nombre'];
    }

    $perdidos = [];

    foreach ($congelada as $f) {
        $clave = $f['verbo'].' '.$f['uri'];

        if (isset($porClave[$clave]) && $f['nombre'] !== null && $porClave[$clave] !== $f['nombre']) {
            $perdidos[] = "{$clave} → se llamaba «{$f['nombre']}» y ahora «{$porClave[$clave]}»";
        }
    }

    expect($perdidos)->toBe([]);
});
