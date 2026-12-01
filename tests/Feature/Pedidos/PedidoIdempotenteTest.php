<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Con mala señal la app reintenta el pago: la misma clave no puede crear un segundo pedido.
it('el mismo pedido con la misma clave se crea una vez y repite la respuesta', function () {
    $e = escenarioPedido();
    $clave = (string) Str::uuid();

    $primera = $this->postJson('/v1/orders/orders', cuerpoPedido($e), ['Idempotency-Key' => $clave])
        ->assertSuccessful();
    $segunda = $this->postJson('/v1/orders/orders', cuerpoPedido($e), ['Idempotency-Key' => $clave])
        ->assertSuccessful()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($segunda->json())->toEqual($primera->json())
        ->and(DB::table('orderssales')->count())->toBe(1);
});

it('la misma clave con otro pedido se rechaza y no crea nada más', function () {
    $e = escenarioPedido();
    $clave = (string) Str::uuid();

    $this->postJson('/v1/orders/orders', cuerpoPedido($e), ['Idempotency-Key' => $clave])->assertSuccessful();

    $otro = cuerpoPedido($e);
    $otro['products'][0]['amount'] = 1;

    $this->postJson('/v1/orders/orders', $otro, ['Idempotency-Key' => $clave])
        ->assertStatus(422)
        ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(DB::table('orderssales')->count())->toBe(1);
});

it('sin clave todo sigue como antes: las apps publicadas no la mandan', function () {
    $e = escenarioPedido();

    $this->postJson('/v1/orders/orders', cuerpoPedido($e))->assertSuccessful();
    $this->postJson('/v1/orders/orders', cuerpoPedido($e))->assertSuccessful();

    expect(DB::table('orderssales')->count())->toBe(2);
});
