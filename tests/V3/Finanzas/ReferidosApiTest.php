<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\ProgramaDeReferidos;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

it('el comprador ve su código de referido y el mapa de metas', function () {
    $p = Pedidos::armar();
    Sanctum::actingAs($p->vecino);

    $r = $this->getJson('/v1/referidos/mio');

    $r->assertOk()->assertJsonStructure([
        'code', 'calificados', 'pendientes', 'domicilios_ganados',
        'proxima_meta', 'faltan_para_meta', 'activo', 'saldo_domicilios', 'metas',
    ]);
    expect($r->json('code'))->toMatch('/^[A-HJKMNP-Z][0-9]{4}$/')
        ->and($r->json('proxima_meta'))->toBe(1);
});

it('el admin ve el monitor de referidos con sus totales', function () {
    $padrino = Pedidos::armar();
    $code = app(ProgramaDeReferidos::class)->codigoDe($padrino->vecino->getKey());

    $amigo = Pedidos::armar();
    app(ProgramaDeReferidos::class)->registrarInvitacion($amigo->vecino->getKey(), $code);

    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/marketing/referidos');

    $r->assertOk()->assertJsonStructure([
        'referidores',
        'totals' => ['activo', 'referidores', 'calificados', 'pendientes', 'domicilios_dados'],
    ]);
    expect($r->json('totals.pendientes'))->toBeGreaterThanOrEqual(1);
});
