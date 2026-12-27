<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as Limitador;
use Illuminate\Support\Facades\Route;

// El tope general del grupo `api`: estaba definido en AppServiceProvider y Laravel no lo aplicaba.
it('el API lleva el tope general y cuenta aparte cada token', function () {
    // Las rutas públicas traen su propio tope, que tapa la cabecera del general: se usa una sin él.
    Route::middleware('api')->get('/v1/_tope', fn () => 'ok');
    $ruta = '/v1/_tope';
    $this->getJson($ruta)->assertHeader('X-RateLimit-Limit', '1000');
    $this->withToken('uno')->getJson($ruta)->assertHeader('X-RateLimit-Limit', '600');

    // Un token que agotó su cupo no frena a otro que sale por la misma IP.
    $limitador = app(Limitador::class);
    for ($i = 0; $i < 600; $i++) {
        $limitador->hit(md5('api'.'token:'.hash('sha256', 'uno')), 60);
    }
    $this->withToken('uno')->getJson($ruta)->assertStatus(429);
    $this->withToken('dos')->getJson($ruta)->assertHeader('X-RateLimit-Remaining', '599');
});
