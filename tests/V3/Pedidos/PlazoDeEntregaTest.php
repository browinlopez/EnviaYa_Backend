<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\PlazoPorDistancia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\V3\Logistica\Flota;
use Tests\V3\Tiempo\Fechas;
use Tests\V3\Ventas\Pedidos;

// El plazo se congela al despachar: subir el estándar no vuelve «a tiempo» lo que llegó tarde.
beforeEach(function () {
    Queue::fake();
    Ajustes::guardar([
        'operacion.tiempo_entrega_min' => 20,
        'operacion.minutos_por_km' => 4,
        'operacion.tiempo_entrega_max' => 60,
    ], null);
});

afterEach(fn () => Carbon::setTestNow());

function plazoDeEntregaEn(?float $km): int
{
    return app(PlazoPorDistancia::class)->minutosPara($km);
}

// Despacha a las 10:00 y entrega `$tardo` minutos después; el vecino vive a ~0,56 km (25 min).
function entregadoTras(int $tardo): OrdersSales
{
    $e = Pedidos::armar();
    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 10:00:00'));
    $id = Flota::despachado($e);
    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 10:00:00')->addMinutes($tardo));
    Flota::entregar($e, $id, $e->domi);
    Carbon::setTestNow();

    return OrdersSales::findOrFail($id);
}

it('el plazo prometido llega a la app en la configuración', function () {
    $this->getJson('/v1/app/config')->assertOk()
        ->assertJsonPath('operation.delivery_time_minutes', 20)
        ->assertJsonPath('operation.delivery_time_per_km', 4)
        ->assertJsonPath('operation.delivery_time_max', 60);
});

it('cuanto más lejos, más minutos, redondeando de cinco en cinco', function () {
    expect(plazoDeEntregaEn(0.8))->toBe(25)->and(plazoDeEntregaEn(3.2))->toBe(35)
        ->and(plazoDeEntregaEn(0.3))->toBeLessThan(plazoDeEntregaEn(4.0));
});

it('el tope evita prometer hora y media en el borde de la cobertura', function () {
    expect(plazoDeEntregaEn(12.5))->toBe(60);
});

it('sin distancia se promete la base', function () {
    expect(plazoDeEntregaEn(null))->toBe(20)->and(plazoDeEntregaEn(0))->toBe(20);
});

it('con los minutos por kilómetro en cero vuelve a ser un plazo único', function () {
    Ajustes::guardar(['operacion.minutos_por_km' => 0], null);

    expect(plazoDeEntregaEn(0.5))->toBe(20)->and(plazoDeEntregaEn(9.0))->toBe(20);
});

it('un tope mal puesto nunca promete menos que la base', function () {
    Ajustes::guardar(['operacion.tiempo_entrega_max' => 10], null);

    expect(plazoDeEntregaEn(8.0))->toBe(20);
});

it('al despachar se congela en la entrega el plazo según la distancia', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    expect(DB::table('sale_fulfillments')->where('sale_id', $id)->value('promised_minutes'))->toBe(25)
        ->and(OrdersSales::findOrFail($id)->promised_minutes)->toBe(25);
});

it('una entrega dentro del plazo cuenta como a tiempo', function () {
    $pedido = entregadoTras(18);

    expect($pedido->delivery_minutes)->toBe(18)->and($pedido->on_time)->toBeTrue()->and($pedido->delay_minutes)->toBe(0);
});

it('una entrega pasada del plazo cuenta el retraso', function () {
    $pedido = entregadoTras(38);

    expect($pedido->on_time)->toBeFalse()->and($pedido->delay_minutes)->toBe(13);
});

it('justo en el minuto del plazo todavía es a tiempo', function () {
    expect(entregadoTras(25)->on_time)->toBeTrue();
});

it('cambiar el estándar no reescribe lo ya entregado', function () {
    $pedido = entregadoTras(30);
    expect($pedido->on_time)->toBeFalse();

    Ajustes::guardar(['operacion.tiempo_entrega_min' => 40], null);

    expect($pedido->fresh()->on_time)->toBeFalse()->and($pedido->fresh()->promised_minutes)->toBe(25);
});

it('un pedido en camino no reporta tiempo de entrega ni se juzga', function () {
    $e = Pedidos::armar();
    $pedido = OrdersSales::findOrFail(Flota::despachado($e));

    expect($pedido->delivery_minutes)->toBeNull()->and($pedido->on_time)->toBeNull()->and($pedido->delay_minutes)->toBeNull();
});

it('una entrega sin plazo prometido tampoco se juzga', function () {
    // La entrega cerrada no se edita en la base: se mira el modelo como si nunca hubiera tenido plazo.
    $pedido = entregadoTras(30);
    $pedido->entrega->promised_minutes = null;

    expect($pedido->delivery_minutes)->toBe(30)->and($pedido->on_time)->toBeNull()->and($pedido->delay_minutes)->toBeNull();
});

it('una entrega anterior a su despacho no se juzga', function () {
    $pedido = entregadoTras(30);
    $pedido->entrega->dispatched_at = Carbon::parse(Fechas::manana().' 11:00:00');

    expect($pedido->delivery_minutes)->toBeNull()->and($pedido->on_time)->toBeNull();
});
