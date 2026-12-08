<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Se fija qué aceptan antes de mover la validación: un required vuelto nullable lo vería la tienda.

/** @return array{e: Pedidos, pedido: ?int} */
function tiendaDelContratoV3(?int $estadoDelPedido = null): array
{
    $e = Pedidos::armar();
    $pedido = null;

    if ($estadoDelPedido === 1) {
        $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])
            ->assertCreated()->json('order.order_id');
    } elseif ($estadoDelPedido === 2) {
        $pedido = Flota::aceptado($e);
    }

    Sanctum::actingAs($e->dueno);

    return ['e' => $e, 'pedido' => $pedido];
}

test('cancelar un pedido exige un motivo', function () {
    // El motivo es lo único que el cliente va a leer.
    $t = tiendaDelContratoV3(1);

    $this->putJson("/v1/negocio/pedidos/{$t['pedido']}/cancelar", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['motivo']);
});

test('un motivo de dos letras no es un motivo', function () {
    $t = tiendaDelContratoV3(1);

    $this->putJson("/v1/negocio/pedidos/{$t['pedido']}/cancelar", ['motivo' => 'ya'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['motivo']);
});

test('un motivo de mas de 500 caracteres se rechaza', function () {
    $t = tiendaDelContratoV3(1);

    $this->putJson("/v1/negocio/pedidos/{$t['pedido']}/cancelar", [
        'motivo' => str_repeat('a', 501),
    ])->assertStatus(422)->assertJsonValidationErrors(['motivo']);
});

test('subir un catalogo exige el archivo', function () {
    tiendaDelContratoV3();

    $this->postJson('/v1/negocio/productos/cargas', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['archivo']);
});

test('el catalogo se valida por EXTENSION y no por tipo adivinado', function () {
    // El .xls BIFF2 de los puntos de venta se adivina como octet-stream: con mimes se rechazaba.
    Storage::fake('local');
    tiendaDelContratoV3();

    $this->postJson('/v1/negocio/productos/cargas', [
        'archivo' => UploadedFile::fake()->create('catalogo.pdf', 10),
    ])->assertStatus(422)->assertJsonValidationErrors(['archivo']);
});

test('un catalogo de mas de 10 MB se rechaza', function () {
    Storage::fake('local');
    tiendaDelContratoV3();

    $this->postJson('/v1/negocio/productos/cargas', [
        'archivo' => UploadedFile::fake()->create('catalogo.xlsx', 10241),
    ])->assertStatus(422)->assertJsonValidationErrors(['archivo']);
});

test('el logo es obligatorio y lo dice en castellano', function () {
    tiendaDelContratoV3();

    $this->postJson('/v1/negocio/me/logo', [])
        ->assertStatus(422)
        ->assertJsonPath('errors.logo.0', 'Elige la imagen del logo.');
});

test('un PDF no sirve de logo', function () {
    Storage::fake('public');
    tiendaDelContratoV3();

    $this->postJson('/v1/negocio/me/logo', [
        'logo' => UploadedFile::fake()->create('logo.pdf', 10),
    ])->assertStatus(422)->assertJsonValidationErrors(['logo']);
});

test('la posicion del domiciliario exige pedido, domiciliario y coordenadas', function () {
    tiendaDelContratoV3();

    $this->postJson('/v1/orders/geolocation', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['domiciliary_id', 'orderSales_id', 'latitude', 'longitude']);
});

test('una posicion con ids que no existen se rechaza', function () {
    // Una posición atada a un pedido inexistente es una fila que nadie podrá leer.
    tiendaDelContratoV3();

    // El domiciliario sale de la sesión: uno ajeno se corta antes de validar.
    $this->postJson('/v1/orders/geolocation', [
        'domiciliary_id' => 999999,
        'orderSales_id' => 999999,
        'latitude' => 10.98,
        'longitude' => -74.79,
    ])->assertForbidden();

    $this->postJson('/v1/orders/geolocation', [
        'orderSales_id' => 999999,
        'latitude' => 10.98,
        'longitude' => -74.79,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['orderSales_id']);
});

test('una latitud que no es un numero se rechaza', function () {
    tiendaDelContratoV3();

    $this->postJson('/v1/orders/geolocation', [
        'orderSales_id' => 1,
        'latitude' => 'por ahi', 'longitude' => -74.79,
    ])->assertStatus(422)->assertJsonValidationErrors(['latitude']);
});

test('mover un pedido exige su id y el estado', function () {
    tiendaDelContratoV3();

    $this->putJson('/v1/negocio/pedidos/estado', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order_id', 'state']);
});

test('solo se puede mover a preparando, en camino o entregado', function () {
    // Volver a 1 es deshacer, y cancelar (5) tiene su puerta porque devuelve inventario y cupos.
    $t = tiendaDelContratoV3(1);

    foreach ([1, 5, 9] as $estado) {
        $this->putJson('/v1/negocio/pedidos/estado', [
            'order_id' => $t['pedido'], 'state' => $estado,
        ])->assertStatus(422)->assertJsonValidationErrors(['state']);
    }
});

test('un user_id que no existe se rechaza al mover el pedido', function () {
    // Es a quién se despacha: un id inventado dejaría el pedido en camino sin quien lo lleve.
    $t = tiendaDelContratoV3(2);

    $this->putJson('/v1/negocio/pedidos/estado', [
        'order_id' => $t['pedido'], 'state' => 3, 'user_id' => 999999,
    ])->assertStatus(422)->assertJsonValidationErrors(['user_id']);
});
