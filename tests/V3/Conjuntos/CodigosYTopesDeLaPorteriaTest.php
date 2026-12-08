<?php

declare(strict_types=1);

use App\Models\Conjunto\ComplexStaff;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un domiciliario que lleva un pedido despachado a la torre 4 del conjunto.
function domiQueLlevaAlConjunto(Conjunto $c): Pedidos
{
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '4', '402');
    Flota::despachado($e);

    return $e;
}

function codigoDe(Pedidos $e): string
{
    Sanctum::actingAs($e->domi);

    return (string) test()->postJson('/v1/domiciliaries/access-code')->assertOk()->json('code');
}

function verificar(array $datos)
{
    return test()->postJson('/v1/conjunto/porteria/verificar', $datos);
}

it('el código vive en la base y no en la caché: vaciarla no deja a nadie en la puerta', function () {
    $c = Conjunto::armar();
    $codigo = codigoDe(domiQueLlevaAlConjunto($c));

    // Vivió en caché, y con Redis caído se emitía y no validaba.
    Cache::flush();
    $c->enTurno();

    verificar(['code' => $codigo])->assertOk()->assertJsonPath('allowed', true);
});

it('una fila caducada olvidada no abre nada: la validez sale de expires_at', function () {
    $c = Conjunto::armar();
    $e = domiQueLlevaAlConjunto($c);
    $codigo = codigoDe($e);

    // La objeción contra la tabla era esta; se responde calculando, no limpiando.
    DB::table('complex_access_codes')->where('code', $codigo)
        ->update(['expires_at' => now()->subDay()]);
    $c->enTurno();

    verificar(['code' => $codigo])->assertNotFound()->assertJsonPath('allowed', false);
});

it('dos celadores con el mismo código anotan una sola entrada', function () {
    $c = Conjunto::armar();
    $codigo = codigoDe(domiQueLlevaAlConjunto($c));
    $c->enTurno();

    verificar(['code' => $codigo])->assertOk();
    verificar(['code' => $codigo])->assertNotFound();

    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(1);
});

it('un código vencido no sirve', function () {
    $c = Conjunto::armar();
    $codigo = codigoDe(domiQueLlevaAlConjunto($c));

    $this->travel(6)->minutes();
    $c->enTurno();

    verificar(['code' => $codigo])->assertNotFound()->assertJsonPath('allowed', false);
    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(0);
});

it('sacar un código nuevo invalida el anterior', function () {
    $c = Conjunto::armar();
    $e = domiQueLlevaAlConjunto($c);
    $viejo = codigoDe($e);
    $nuevo = codigoDe($e);

    $c->enTurno();
    verificar(['code' => $viejo])->assertNotFound();
    verificar(['code' => $nuevo])->assertOk()->assertJsonPath('allowed', true);
});

it('si no lo dejan pasar el código no se gasta, y gastado se puede sacar otro', function () {
    $c = Conjunto::armar();
    $e = domiQueLlevaAlConjunto($c);
    $codigo = codigoDe($e);

    $otro = Conjunto::armar();
    $otro->enTurno();
    verificar(['code' => $codigo])->assertOk()->assertJsonPath('reason', 'sin_pedidos');

    $c->enTurno();
    verificar(['code' => $codigo])->assertOk()->assertJsonPath('allowed', true);
    verificar(['code' => $codigo])->assertNotFound();

    expect(codigoDe($e))->not->toBe($codigo);
});

it('sin pedidos aquí no se entrega la ficha del domiciliario', function () {
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $codigo = codigoDe($e);

    $c->enTurno();
    $r = verificar(['code' => $codigo])->assertOk()->assertJsonPath('allowed', false)->assertJsonPath('reason', 'sin_pedidos');

    expect($r->json())->not->toHaveKey('domiciliary')->not->toHaveKey('orders');
});

it('un domiciliario desactivado, o con la cuenta deshabilitada, no entra aunque lleve pedidos', function (string $que) {
    $c = Conjunto::armar();
    $e = domiQueLlevaAlConjunto($c);
    $codigo = codigoDe($e);
    $que === 'domiciliario'
        ? DB::table('couriers')->where('user_id', $e->domi->getKey())->update(['status' => 0])
        : DB::table('users')->where('id', $e->domi->getKey())->update(['status' => 0]);

    $c->enTurno();
    $r = verificar(['code' => $codigo])->assertOk()->assertJsonPath('reason', 'domiciliario_inactivo');

    expect($r->json())->not->toHaveKeys(['domiciliary', 'orders'])
        ->and(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(0);
})->with(['domiciliario', 'cuenta']);

it('la verificación tiene tope por minuto para cada celador', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    verificar(['document' => '89999999'])->assertNotFound();
    for ($i = 0; $i < 40; $i++) {
        verificar(['document' => (string) (90000000 + $i)]);
    }

    verificar(['document' => '91111111'])->assertStatus(429);
});

it('y tope por conjunto, repartido entre celadores; otro conjunto no lo paga', function () {
    $c = Conjunto::armar();
    $celadores = collect(range(1, 4))->map(function () use ($c) {
        $u = Conjunto::personal(ComplexStaff::ROL_CELADOR, $c->id);
        DB::table('complex_shifts')->insert(['complex_id' => $c->id, 'user_id' => $u->getKey(), 'started_at' => now()]);

        return $u;
    });

    foreach ($celadores as $u) {
        Sanctum::actingAs($u);
        for ($i = 0; $i < 30; $i++) {
            verificar(['document' => (string) (80000000 + $i)])->assertNotFound();
        }
    }

    $c->enTurno();
    verificar(['document' => '81111111'])->assertStatus(429);

    $otro = Conjunto::armar();
    $otro->enTurno();
    verificar(['document' => '81111111'])->assertNotFound();
});
