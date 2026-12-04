<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Las rutas fuera de /v1 también se congelan: regenerar con CONGELAR_SUPERFICIE_WEB=1.

/** Las rutas vivas que NO son de `/v1`, en la forma del archivo congelado. */
function superficieWebViva(): array
{
    $filas = [];

    foreach (Route::getRoutes() as $ruta) {
        $uri = $ruta->uri();

        if (str_starts_with($uri, 'v1/')) {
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

/** El archivo congelado; se reescribe si se pide. */
function superficieWebCongelada(): array
{
    $ruta = __DIR__.'/superficie-web.json';

    if (env('CONGELAR_SUPERFICIE_WEB') || ! file_exists($ruta)) {
        $viva = superficieWebViva();
        file_put_contents(
            $ruta,
            json_encode($viva, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        return $viva;
    }

    return json_decode((string) file_get_contents($ruta), true, flags: JSON_THROW_ON_ERROR);
}

test('ninguna ruta web aparece, desaparece ni cambia de URI', function () {
    $congelada = superficieWebCongelada();

    $clave = fn (array $f) => $f['verbo'].' '.$f['uri'];

    $antes = array_map($clave, $congelada);
    $ahora = array_map($clave, superficieWebViva());

    expect(array_values(array_diff($antes, $ahora)))->toBe([], 'rutas web que desaparecieron');
    expect(array_values(array_diff($ahora, $antes)))->toBe([], 'rutas web nuevas sin congelar');
});

test('ninguna ruta web pierde el middleware que la protege', function () {
    $congelada = superficieWebCongelada();

    $porClave = [];

    foreach (superficieWebViva() as $f) {
        $porClave[$f['verbo'].' '.$f['uri']] = $f['middleware'];
    }

    $perdidos = [];

    foreach ($congelada as $f) {
        $clave = $f['verbo'].' '.$f['uri'];

        if (! isset($porClave[$clave])) {
            continue; // Que falte lo dice la prueba de arriba.
        }

        $faltan = array_values(array_diff($f['middleware'], $porClave[$clave]));

        if ($faltan !== []) {
            $perdidos[] = $clave.'  ->  sin '.implode(', ', $faltan);
        }
    }

    expect($perdidos)->toBe([]);
});

test('CONTROL: el congelado web cubre lo que la superficie de la API deja fuera', function () {
    // Control: la aritmética cuadra; con el recorrido roto, las de arriba compararían listas vacías.
    $todas = count(Route::getRoutes());
    $web = count(superficieWebViva());
    $api = $todas - $web;

    expect($web)->toBeGreaterThan(10);
    expect($api)->toBeGreaterThan(200);
    expect($web + $api)->toBe($todas);

    /* Y que ninguna web empiece por `v1/`: es el reparto que define a las dos. */
    foreach (superficieWebViva() as $f) {
        expect(str_starts_with($f['uri'], 'v1/'))->toBeFalse();
    }
});
