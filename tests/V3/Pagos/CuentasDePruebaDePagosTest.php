<?php

declare(strict_types=1);

use App\Models\Area;
use App\Services\MediosDePago;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Bold::falso();
    MediosDePago::olvidar();
});

function comoGestorDeAjustes(): void
{
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]));
}

function mediosQueVe($persona): array
{
    Sanctum::actingAs($persona);

    return array_column(test()->getJson('/v1/paymentMethods')->assertOk()->json(), 'methods_id');
}

it('en «Solo cuentas de prueba» el medio lo ven y lo usan solo las cuentas de la lista', function () {
    $e = Pedidos::armar();
    $otra = Personas::con(1);

    comoGestorDeAjustes();
    $this->putJson('/v1/admin/payment-methods/6', ['estado' => 'pruebas'])->assertOk()->assertJsonPath('estado', 'pruebas');
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => strtoupper($e->vecino->email)])->assertCreated();

    expect(mediosQueVe($e->vecino))->toContain(6)
        ->and(mediosQueVe($otra))->not->toContain(6);

    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 6, 'payment_method' => ['phone' => '3001234567']])
        ->assertCreated();

    // Quitarla de la lista le cierra el medio al momento, sin esperar la caché.
    comoGestorDeAjustes();
    $this->deleteJson('/v1/admin/payment-test-accounts/'.$e->vecino->getKey())->assertOk();
    expect(mediosQueVe($e->vecino))->not->toContain(6);
    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 6, 'payment_method' => ['phone' => '3001234567']])
        ->assertStatus(422);
});

it('encendido lo ve todo el mundo y apagado nadie, ni las cuentas de prueba', function () {
    $e = Pedidos::armar();
    comoGestorDeAjustes();
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => $e->vecino->email])->assertCreated();

    $this->putJson('/v1/admin/payment-methods/4', ['estado' => 'encendido'])->assertOk();
    expect(mediosQueVe(Personas::con(1)))->toContain(4);

    comoGestorDeAjustes();
    $this->putJson('/v1/admin/payment-methods/4', ['estado' => 'apagado'])->assertOk();
    expect(mediosQueVe($e->vecino))->not->toContain(4);

    // El panel de antes manda `status` 0/1 y sigue funcionando.
    comoGestorDeAjustes();
    $this->putJson('/v1/admin/payment-methods/4', ['status' => 1])->assertOk()->assertJsonPath('estado', 'encendido');
});

it('el panel lista las cuentas de prueba con quién las agregó, y un correo que no existe da 404', function () {
    $vecina = Personas::con(1);
    comoGestorDeAjustes();
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => $vecina->email])->assertCreated();
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => $vecina->email])->assertCreated();
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => 'nadie@gmail.com'])->assertNotFound();

    $lista = $this->getJson('/v1/admin/payment-test-accounts')->assertOk()->json('data');
    expect($lista)->toHaveCount(1)
        ->and($lista[0]['email'])->toBe($vecina->email)
        ->and($lista[0]['agregada_por'])->not->toBeNull()
        ->and($this->getJson('/v1/admin/payment-methods')->json('methods.0'))->toHaveKey('estado');
});

it('cambiar el estado o la lista exige poder gestionar los ajustes', function () {
    Sanctum::actingAs(Personas::con(1));
    $this->putJson('/v1/admin/payment-methods/6', ['estado' => 'pruebas'])->assertForbidden();
    $this->postJson('/v1/admin/payment-test-accounts', ['email' => 'x@gmail.com'])->assertForbidden();
});
