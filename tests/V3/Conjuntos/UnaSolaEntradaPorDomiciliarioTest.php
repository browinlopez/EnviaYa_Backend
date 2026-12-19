<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un domiciliario adentro es una sola entrada abierta: otro código no abre una segunda.
function domiEnLaPuerta(Conjunto $c): Pedidos
{
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '4', '402');
    Flota::despachado($e);

    return $e;
}

function codigoNuevo(Pedidos $e): string
{
    Sanctum::actingAs($e->domi);

    return (string) test()->postJson('/v1/domiciliaries/access-code')->assertOk()->json('code');
}

function escanear(Conjunto $c, string $codigo)
{
    Sanctum::actingAs($c->celador);

    return test()->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo]);
}

it('con un segundo código, quien ya está adentro no entra otra vez', function () {
    $c = Conjunto::armar();
    $e = domiEnLaPuerta($c);
    $c->enTurno();

    $primera = escanear($c, codigoNuevo($e))->assertOk()->json('entry_id');
    $otra = codigoNuevo($e);

    escanear($c, $otra)->assertStatus(409)
        ->assertJsonPath('allowed', false)
        ->assertJsonPath('reason', 'ya_adentro')
        ->assertJsonPath('entry_id', $primera);

    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(1);
    // El código no se gasta: si le marcan la salida, ese mismo sirve para volver a entrar.
    expect(DB::table('complex_access_codes')->where('code', $otra)->value('used_at'))->toBeNull();
});

it('con la salida marcada, vuelve a entrar', function () {
    $c = Conjunto::armar();
    $e = domiEnLaPuerta($c);
    $c->enTurno();

    $primera = escanear($c, codigoNuevo($e))->assertOk()->json('entry_id');
    $otra = codigoNuevo($e);
    Sanctum::actingAs($c->celador);
    test()->putJson("/v1/conjunto/porteria/entradas/{$primera}/salida")->assertOk();

    escanear($c, $otra)->assertOk()->assertJsonPath('allowed', true);
    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(2);
});

it('por cédula tampoco abre una segunda entrada', function () {
    $c = Conjunto::armar();
    $e = domiEnLaPuerta($c);
    $c->enTurno();
    escanear($c, codigoNuevo($e))->assertOk();

    $cedula = '71234567';
    DB::table('couriers')->where('user_id', $e->domi->getKey())->update(['document' => $cedula]);
    Sanctum::actingAs($c->celador);
    test()->postJson('/v1/conjunto/porteria/verificar', ['document' => $cedula])
        ->assertStatus(409)->assertJsonPath('reason', 'ya_adentro');

    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(1);
});

it('una entrada sin salida de ayer no lo deja afuera hoy', function () {
    $c = Conjunto::armar();
    $e = domiEnLaPuerta($c);
    $c->enTurno();
    escanear($c, codigoNuevo($e))->assertOk();

    DB::table('complex_entries')->where('complex_id', $c->id)->update(['created_at' => now()->subDay()]);

    escanear($c, codigoNuevo($e))->assertOk()->assertJsonPath('allowed', true);
});
