<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Un texto cabe en mil letras; una tarjeta de pedido, en treinta mil, y solo los tipos que existen.

beforeEach(function () {
    Queue::fake();
});

function mandarAlChatConTope(string $contenido, bool $conNegocio = false): TestResponse
{
    $escribe = Personas::con(1);
    $cuerpo = ['user_id' => $escribe->getKey(), 'content' => $contenido];

    // Una preorden solo viaja en el chat de un negocio, del que es dueño quien la recibe.
    if ($conNegocio) {
        [$recibe, $negocio] = Tiendas::conDueno();
        $cuerpo['busines_id'] = $negocio->id;
    } else {
        $recibe = Personas::con(2);
    }

    Sanctum::actingAs($escribe);

    return test()->postJson('/v1/chats/send-message', $cuerpo + ['recipient_id' => $recibe->getKey()]);
}

function tarjetaDePedidoLarga(int $productos, string $tipo = 'preorder'): string
{
    return (string) json_encode([
        'type' => $tipo,
        'de' => 'cliente',
        'items' => array_map(fn ($i) => [
            'name' => "Producto número {$i} con nombre largo de los de verdad",
            'price' => 4600 + $i,
            'image' => 'https://media.vecipaya.com/catalogo/producto-'.$i.'.jpg',
        ], range(1, $productos)),
    ]);
}

test('un mensaje escrito corriente pasa', function () {
    mandarAlChatConTope('¿Tiene leche deslactosada?')->assertCreated();
});

test('un texto de mas de mil letras se rechaza', function () {
    mandarAlChatConTope(str_repeat('a', 1001))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['content']);
});

test('una tarjeta de pedido pasa aunque supere las mil letras', function () {
    // Es el caso que dio origen al tope doble: cuatro productos ya se pasaban.
    $tarjeta = tarjetaDePedidoLarga(20);

    expect(strlen($tarjeta))->toBeGreaterThan(1000);

    mandarAlChatConTope($tarjeta, conNegocio: true)->assertCreated();
});

test('envolver un texto largo en un JSON cualquiera NO salta el tope', function () {
    // Sin la lista blanca de tipos, bastaba con que el contenido pareciera JSON.
    mandarAlChatConTope(tarjetaDePedidoLarga(20, 'loquesea'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['content']);
});

test('ni siquiera una tarjeta pasa de treinta mil', function () {
    mandarAlChatConTope((string) json_encode(['type' => 'preorder', 'relleno' => str_repeat('a', 31000)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['content']);
});
