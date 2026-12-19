<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('la última entrega del domiciliario llega en ISO 8601, la misma fecha que su entrega', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e, unidades: 2);
    Flota::entregar($e, $id, $e->domi);

    Flota::como($e->dueno);
    $this->getJson('/v1/negocio/efectivo')->assertOk()->assertJsonPath('domiciliarios.0.ultima_entrega', null);

    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", [
        'amount' => 2000, 'idempotency_key' => (string) Str::uuid(),
    ])->assertCreated();

    $r = $this->getJson('/v1/negocio/efectivo')->assertOk();
    $ultima = $r->json('domiciliarios.0.ultima_entrega');

    expect($ultima)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($ultima)->toBe($r->json('entregas.0.fecha'))
        ->and(DB::table('cash_deposits')->where('courier_id', $domi)->count())->toBe(1);
});
