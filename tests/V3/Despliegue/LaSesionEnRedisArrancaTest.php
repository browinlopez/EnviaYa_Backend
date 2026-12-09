<?php

declare(strict_types=1);

use Illuminate\Session\Store as SesionDeLaravel;

/* El contenedor moria al arrancar: SessionManager:140 llama a setConnection() sobre el almacen. */

it('arranca la sesion en redis sobre el almacen tolerante', function () {
    config([
        'cache.default' => 'redis',
        'session.driver' => 'redis',
        'session.store' => 'redis',
        'session.connection' => null,
    ]);

    $sesion = app('session')->driver('redis');

    expect($sesion)->toBeInstanceOf(SesionDeLaravel::class);
});

it('el almacen pasa la conexion al de verdad', function () {
    $almacen = Cache::store('redis')->getStore();

    $almacen->setConnection('otra');

    $reflejo = new ReflectionProperty($almacen, 'real');
    $real = $reflejo->getValue($almacen);

    expect((new ReflectionProperty($real, 'connection'))->getValue($real))->toBe('otra');
});
