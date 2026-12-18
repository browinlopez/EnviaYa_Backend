<?php

declare(strict_types=1);

// Alertas solo del panel: pedido sin domiciliario y negocio en pausa dentro de su horario.

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function alertasDelInicio(): array
{
    Sanctum::actingAs(Personas::con(4));

    return test()->getJson('/v1/admin/overview?range=7')->assertOk()->json('totals');
}

it('un pedido aceptado sin domiciliario cuenta solo después de la espera fijada', function () {
    Ajustes::guardar(['operacion.minutos_sin_domiciliario' => 15], null);
    $e = Pedidos::armar();
    $antes = alertasDelInicio()['waiting_courier'];

    Flota::aceptado($e);
    expect(alertasDelInicio()['waiting_courier'])->toBe($antes);

    $this->travel(16)->minutes();
    expect(alertasDelInicio()['waiting_courier'])->toBe($antes + 1);
});

it('un pedido ya con domiciliario no cuenta como esperando', function () {
    $e = Pedidos::armar();
    Flota::despachado($e);
    $antes = alertasDelInicio()['waiting_courier'];

    $this->travel(30)->minutes();
    expect(alertasDelInicio()['waiting_courier'])->toBe($antes);
});

it('un negocio sin horario en pausa cuenta como en pausa en su horario', function () {
    $e = Pedidos::armar();
    $antes = alertasDelInicio()['paused_in_hours'];

    DB::table('businesses')->where('id', $e->negocio->id)->update(['is_accepting_orders' => false]);

    expect(alertasDelInicio()['paused_in_hours'])->toBe($antes + 1);
});

it('el panel recibe la espera máxima con las demás reglas', function () {
    Ajustes::guardar(['operacion.minutos_sin_domiciliario' => 20], null);
    Sanctum::actingAs(Personas::con(4));

    expect($this->getJson('/v1/admin/me/permissions')->assertOk()->json('rules.minutes_without_courier'))->toBe(20);
});
