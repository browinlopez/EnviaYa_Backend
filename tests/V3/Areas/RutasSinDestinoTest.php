<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Una ruta a un método borrado solo falla cuando alguien la llama en producción.
test('cada ruta de la API resuelve a un metodo que existe', function () {
    $rotas = [];

    foreach (Route::getRoutes() as $ruta) {
        $accion = $ruta->getAction('uses');

        if (! is_string($accion) || ! str_contains($accion, '@')) {
            continue;
        }

        [$clase, $metodo] = explode('@', $accion, 2);

        if (! class_exists($clase)) {
            $rotas[] = "{$ruta->uri()} → la clase {$clase} no existe";

            continue;
        }

        if (! method_exists($clase, $metodo)) {
            $rotas[] = "{$ruta->uri()} → {$clase}::{$metodo}() no existe";
        }
    }

    expect($rotas)->toBe([]);
});

test('cada middleware con nombre existe', function () {
    $router = app('router');
    $alias = $router->getMiddleware();
    $faltan = [];

    foreach ($alias as $nombre => $clase) {
        if (! class_exists($clase)) {
            $faltan[] = "{$nombre} → {$clase}";
        }
    }

    foreach (Route::getRoutes() as $ruta) {
        foreach ($ruta->gatherMiddleware() as $mw) {
            if (! is_string($mw)) {
                continue;
            }

            $base = explode(':', $mw)[0];

            if (class_exists($base) || isset($alias[$base])) {
                continue;
            }

            if (in_array($base, ['api', 'web'], true)) {
                continue;
            }

            $faltan[] = "{$ruta->uri()} usa el middleware desconocido «{$base}»";
        }
    }

    expect(array_values(array_unique($faltan)))->toBe([]);
});
