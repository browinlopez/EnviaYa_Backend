<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Posición, entregas y flota recibían el domiciliario o el negocio en el cuerpo sin cotejarlo.

it('solo el domiciliario asignado manda posiciones del pedido', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e);
    $punto = fn (int $quien) => ['domiciliary_id' => $quien, 'orderSales_id' => $id, 'latitude' => 4.61, 'longitude' => -74.08];

    foreach ([$e->vecino, $e->dueno, $otro] as $atacante) {
        Flota::como($atacante);
        $this->postJson('/v1/orders/geolocation', $punto($domi))->assertForbidden();
    }
    Flota::como($otro);
    $this->postJson('/v1/orders/geolocation', $punto(Flota::domiId($otro)))->assertForbidden();
    expect(DB::table('courier_location_history')->count())->toBe(0);

    Flota::como($e->domi);
    $this->postJson('/v1/orders/geolocation', $punto($domi))->assertCreated();
    expect(DB::table('courier_location_history')->where('courier_id', $domi)->count())->toBe(1);
});

it('las entregas del domiciliario las ven él y el equipo, nadie más', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);

    foreach ([$e->vecino, $e->dueno, Flota::otroDomi($e->negocio)] as $curioso) {
        Flota::como($curioso);
        $this->postJson('/v1/domiciliaries/incomeDomiciliary', ['domiciliary_id' => $domi])
            ->assertForbidden()->assertJsonMissingPath('total_deliveries');
    }
    foreach ([$e->domi, Personas::con(4)] as $quien) {
        Flota::como($quien);
        $this->postJson('/v1/domiciliaries/incomeDomiciliary', ['domiciliary_id' => $domi])
            ->assertOk()->assertJsonStructure(['total_deliveries', 'weekly_current_total']);
    }
});

it('la flota de una tienda la listan su dueño y el equipo, nadie más', function () {
    $e = Pedidos::armar();
    $url = '/v1/domiciliaries/listDomiciliariesByBusiness?busines_id='.$e->negocio->id;

    foreach ([Tiendas::conDueno()[0], $e->vecino, $e->domi] as $curioso) {
        Flota::como($curioso);
        $this->getJson($url)->assertForbidden()->assertJsonMissingPath('domiciliaries');
    }
    foreach ([$e->dueno, Personas::con(4)] as $quien) {
        Flota::como($quien);
        $this->getJson($url)->assertOk()->assertJsonPath('busines_id', $e->negocio->id);
    }
});
