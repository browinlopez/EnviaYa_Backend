<?php

declare(strict_types=1);

use App\Services\Conjuntos\PedidosSinEntrada;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Mediodía fijo: ninguna de estas pruebas puede cruzar la medianoche.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2099-12-28 12:00', 'America/Bogota')));
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: Conjunto, 1: Pedidos} */
function conjuntoConDomi(): array
{
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '4', '402');
    $c->enTurno();

    return [$c, $e];
}

function pasarPorLaPorteria(Conjunto $c, Pedidos $e): TestResponse
{
    Sanctum::actingAs($e->domi);
    $codigo = (string) test()->postJson('/v1/domiciliaries/access-code')->assertOk()->json('code');
    Sanctum::actingAs($c->celador);

    return test()->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo]);
}

function libroDelPeriodo(Conjunto $c, string $desde = '2099-12-28', string $hasta = '2099-12-28'): array
{
    Sanctum::actingAs($c->dueno);

    return test()->getJson("/v1/conjunto/reportes?desde={$desde}&hasta={$hasta}")->assertOk()->json('libro');
}

it('si vuelve con pedidos nuevos sin salida marcada, se suman a la misma entrada', function () {
    [$c, $e] = conjuntoConDomi();
    $primero = Flota::despachado($e);
    $entrada = pasarPorLaPorteria($c, $e)->assertOk()->assertJsonPath('orders_added', 0)->json('entry_id');

    $segundo = Flota::despachado($e);
    $tercero = Flota::despachado($e);
    pasarPorLaPorteria($c, $e)->assertOk()->assertJsonPath('allowed', true)
        ->assertJsonPath('entry_id', $entrada)->assertJsonPath('orders_added', 2)->assertJsonCount(3, 'orders');

    expect(DB::table('complex_entry_sales')->where('complex_entry_id', $entrada)->orderBy('sale_id')->pluck('sale_id')->all())
        ->toBe([$primero, $segundo, $tercero])
        ->and(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(1);

    pasarPorLaPorteria($c, $e)->assertStatus(409)->assertJsonPath('reason', 'ya_adentro');
});

it('el día, la torre y el domiciliario cuentan los mismos pedidos, cada uno una vez', function () {
    [$c, $e] = conjuntoConDomi();
    Flota::despachado($e);
    Flota::despachado($e);
    $entrada = pasarPorLaPorteria($c, $e)->assertOk()->json('entry_id');
    $this->putJson("/v1/conjunto/porteria/entradas/{$entrada}/salida")->assertOk();
    // Vuelve a entrar con los mismos dos: son dos entradas, pero siguen siendo dos pedidos.
    pasarPorLaPorteria($c, $e)->assertOk();

    $libro = libroDelPeriodo($c);
    expect($libro['entradas'])->toBe(2)
        ->and($libro['pedidos_recibidos'])->toBe(2)
        ->and($libro['por_dia'][0]['pedidos'])->toBe(2)
        ->and($libro['por_torre'])->toBe([['torre' => '4', 'pedidos' => 2]])
        ->and($libro['domiciliarios'][0])->toMatchArray(['pedidos' => 2, 'entradas' => 2])
        ->and($libro['pedidos_sin_registro'])->toBe(0);
});

it('recupera el pedido entregado mientras el domiciliario estaba adentro, y una sola vez', function () {
    [$c, $e] = conjuntoConDomi();
    Flota::despachado($e);
    $entrada = pasarPorLaPorteria($c, $e)->assertOk()->json('entry_id');
    $perdido = Flota::despachado($e);
    Carbon::setTestNow(now()->addMinutes(20));
    Flota::entregar($e, $perdido, $e->domi);
    expect(libroDelPeriodo($c)['pedidos_sin_registro'])->toBe(1);

    app(PedidosSinEntrada::class)->recuperar();
    $fila = DB::table('complex_entry_sales')->where('sale_id', $perdido)->get();
    expect($fila)->toHaveCount(1)
        ->and((int) $fila[0]->complex_entry_id)->toBe($entrada)
        ->and($fila[0]->recovered_at)->not->toBeNull()
        ->and(app(PedidosSinEntrada::class)->recuperar())->toBe(0);
    expect(libroDelPeriodo($c))->toMatchArray(['pedidos_recibidos' => 2, 'pedidos_sin_registro' => 0, 'entradas' => 1]);
});

it('no une pedidos a otro conjunto, a otro domiciliario, a otro día ni a una entrada ya cerrada', function (string $caso) {
    [$c, $e] = conjuntoConDomi();
    Flota::despachado($e);
    $entrada = pasarPorLaPorteria($c, $e)->assertOk()->json('entry_id');
    $perdido = Flota::despachado($e);
    Carbon::setTestNow(now()->addHour());
    Flota::entregar($e, $perdido, $e->domi);
    DB::table('complex_entries')->where('id', $entrada)->update(match ($caso) {
        'otro conjunto' => ['complex_id' => Conjunto::armar()->id],
        'otro domiciliario' => ['courier_id' => Flota::domiId(Flota::otroDomi($e->negocio))],
        'otro día' => ['created_at' => now()->subDay()],
        'ya había salido' => ['exited_at' => now()->subMinutes(30)],
    });

    app(PedidosSinEntrada::class)->recuperar();
    expect(DB::table('complex_entry_sales')->where('sale_id', $perdido)->exists())->toBeFalse();
})->with(['otro conjunto', 'otro domiciliario', 'otro día', 'ya había salido']);

it('debajo del QR sale cuántos pedidos lleva, juntos por conjunto', function () {
    [$c, $e] = conjuntoConDomi();
    $ids = [Flota::despachado($e), Flota::despachado($e)];

    Sanctum::actingAs($e->domi);
    $r = $this->postJson('/v1/domiciliaries/access-code')->assertOk()
        ->assertJsonPath('orders_count', 2)->assertJsonCount(1, 'complexes')
        ->assertJsonPath('complexes.0.complex_id', $c->id)
        ->assertJsonPath('complexes.0.orders.0.tower', '4');
    expect(array_column($r->json('complexes.0.orders'), 'orderSales_id'))->toBe($ids);
});
