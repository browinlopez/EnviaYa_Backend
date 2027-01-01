<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Avisos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocio\PedidosFechados;
use Tests\V3\Negocios\Tiendas;

// La app publicada no se actualiza hasta enero: sin `per_page` ni `cursor` responde como antes.

/** @return array{0: TestResponse, 1: int} la respuesta y cuántas consultas hizo */
function conConsultas(callable $pedir): array
{
    // Una vuelta antes: lo que se guarda en memoria la primera vez no es costo por fila.
    $pedir();
    $n = 0;
    DB::listen(function () use (&$n) {
        $n++;
    });
    $respuesta = $pedir();

    return [$respuesta, $n];
}

/** @return list<mixed> todas las filas recorriendo el cursor hasta el final */
function recorrerCursor(callable $pagina): array
{
    $filas = [];
    $cursor = '';
    for ($vueltas = 0; $vueltas < 20; $vueltas++) {
        $r = $pagina($cursor)->assertOk();
        $filas = [...$filas, ...$r->json('data')];
        $cursor = $r->json('meta.next_cursor');
        if ($cursor === null) {
            expect($r->json('meta.has_more'))->toBeFalse();
            break;
        }
    }

    return $filas;
}

it('la campana: sin parámetros la forma de siempre; con cursor, tandas del más nuevo hacia atrás sin repetir', function () {
    $vecino = Personas::con(1);
    foreach (range(1, 7) as $i) {
        Avisos::para($vecino->getKey(), 'pedido_listo', "Aviso {$i}", push: false);
    }
    // Dos en el mismo instante: el cursor no puede saltarse ni repetir ninguno.
    DB::table('notifications')->where('user_id', $vecino->getKey())->update(['notified_at' => DB::raw("date_trunc('second', now()) + (id % 3) * interval '1 second'")]);

    Sanctum::actingAs($vecino);
    $antes = $this->getJson('/v1/users/notifications')->assertOk()->assertJsonMissingPath('meta')->assertJsonPath('unread', 7);
    $deSiempre = collect($antes->json('notifications'))->pluck('notification_id')->all();

    $primera = $this->getJson('/v1/users/notifications?cursor=&per_page=3')->assertOk()
        ->assertJsonCount(3, 'data')->assertJsonPath('meta.per_page', 3)->assertJsonPath('meta.has_more', true)
        ->assertJsonPath('unread', 7)->assertJsonMissingPath('notifications');
    expect(array_keys($primera->json('meta')))->toBe(['per_page', 'next_cursor', 'has_more']);

    $todas = recorrerCursor(fn ($c) => $this->getJson('/v1/users/notifications?per_page=3&cursor='.urlencode((string) $c)));
    expect(collect($todas)->pluck('notification_id')->all())->toBe($deSiempre);
});

it('la conversación: sin cursor todos los mensajes; con cursor, del más nuevo hacia atrás y cada tanda en orden', function () {
    [$dueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = 0;
    foreach (range(1, 5) as $i) {
        $chat = (int) $this->postJson('/v1/chats/send-message', [
            'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => "Mensaje {$i}",
        ])->assertCreated()->json('chat_id');
    }

    $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk()->assertJsonCount(5, 'messages')->assertJsonMissingPath('meta');

    $primera = $this->postJson('/v1/chats/messages', ['chat_id' => $chat, 'cursor' => '', 'per_page' => 2])->assertOk()
        ->assertJsonPath('chat_id', $chat)->assertJsonCount(2, 'participants')->assertJsonMissingPath('messages');
    expect(collect($primera->json('data'))->pluck('content')->all())->toBe(['Mensaje 4', 'Mensaje 5']);

    $todas = recorrerCursor(fn ($c) => $this->postJson('/v1/chats/messages', ['chat_id' => $chat, 'cursor' => (string) $c, 'per_page' => 2]));
    expect(collect($todas)->pluck('content')->all())->toBe(['Mensaje 4', 'Mensaje 5', 'Mensaje 2', 'Mensaje 3', 'Mensaje 1']);
});

it('la lista de chats: sin página el arreglo de siempre; por páginas, el mismo orden y la cuenta', function () {
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    foreach (range(1, 3) as $i) {
        [$dueno] = Tiendas::conDueno();
        $chat = $this->postJson('/v1/chats/send-message', ['user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => "Hola {$i}"])
            ->assertCreated()->json('chat_id');
        // En una transacción `now()` no avanza: cada chat con su hora para que el orden no empate.
        DB::table('messages')->where('chat_id', $chat)->update(['created_at' => now()->subMinutes([2, 9, 5][$i - 1])]);
    }

    $deSiempre = $this->postJson('/v1/chats/user-chats', ['user_id' => $vecino->getKey()])->assertOk()->json();
    expect(array_is_list($deSiempre))->toBeTrue()->and($deSiempre)->toHaveCount(3);

    $pagina = fn (int $n) => $this->postJson('/v1/chats/user-chats', ['user_id' => $vecino->getKey(), 'per_page' => 2, 'page' => $n])->assertOk();
    $uno = $pagina(1)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.has_more', true);
    $dos = $pagina(2)->assertJsonCount(1, 'data')->assertJsonPath('meta.has_more', false);
    expect([...collect($uno->json('data'))->pluck('chat_id'), ...collect($dos->json('data'))->pluck('chat_id')])
        ->toBe(collect($deSiempre)->pluck('chat_id')->all());
});

it('mis pedidos y el tablero de la tienda: forma de siempre sin página; con página, los conteos son de todo', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-18 12:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $comprador = PedidosFechados::comprador();
    $ids = collect(range(1, 3))->map(fn () => PedidosFechados::crear($negocio, $comprador, now(), PedidosFechados::ACEPTADO))
        ->push(PedidosFechados::crear($negocio, $comprador, now()))->all();

    Sanctum::actingAs($dueno);
    $tablero = $this->getJson('/v1/negocio/pedidos')->assertOk()->assertJsonMissingPath('meta')->assertJsonCount(4, 'orders');
    $this->getJson('/v1/negocio/pedidos?per_page=3')->assertOk()->assertJsonCount(3, 'data')->assertJsonMissingPath('orders')
        ->assertJsonPath('meta.total', 4)->assertJsonPath('totales', $tablero->json('totales'))
        ->assertJsonPath('business', $tablero->json('business'));

    Sanctum::actingAs(User::findOrFail((int) DB::table('buyers')->where('id', $comprador)->value('user_id')));
    $this->postJson('/v1/orders/user')->assertOk()->assertJsonCount(4, 'orders')->assertJsonMissingPath('meta');
    $this->postJson('/v1/orders/user', ['per_page' => 3, 'page' => 2])->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 4)->assertJsonPath('data.0.order_id', $ids[0]);
    Carbon::setTestNow();
});

it('el fiado: los cupos de todos los clientes en las mismas consultas, tenga dos o doce', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $clientes = fn (int $n) => collect(range(1, $n))->each(fn () => DB::table('store_credits')->insert([
        'business_id' => $negocio->id, 'user_id' => Personas::con(1)->getKey(), 'credit_limit' => 10000,
    ]));
    Sanctum::actingAs($dueno);

    $clientes(2);
    [, $conDos] = conConsultas(fn () => $this->getJson('/v1/negocio/creditos')->assertOk()->assertJsonCount(2, 'clientes'));
    $clientes(10);
    [$r, $conDoce] = conConsultas(fn () => $this->getJson('/v1/negocio/creditos')->assertOk()->assertJsonCount(12, 'clientes'));
    expect($conDoce)->toBe($conDos)->and($r->json('clientes.0.limite'))->toEqual(10000);

    $this->getJson('/v1/negocio/creditos?per_page=5&page=3')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 12)->assertJsonPath('resumen', $r->json('resumen'));
});

it('la flota: el efectivo y los papeles de los domiciliarios no cuestan una consulta por cada uno', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Flota::otroDomi($negocio);
    Flota::como($dueno);
    [, $conUno] = conConsultas(fn () => $this->getJson('/v1/negocio/domiciliarios')->assertOk()->assertJsonCount(1, 'domiciliaries'));

    foreach (range(1, 4) as $i) {
        Flota::otroDomi($negocio);
    }
    [, $conCinco] = conConsultas(fn () => $this->getJson('/v1/negocio/domiciliarios')->assertOk()->assertJsonCount(5, 'domiciliaries'));
    expect($conCinco)->toBe($conUno);
});

it('ingresos por rango: el día a día cuesta lo mismo con cinco días que con treinta', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    [$corto, $cinco] = conConsultas(fn () => $this->getJson('/v1/negocio/ingresos?desde=2026-11-01&hasta=2026-11-05')->assertOk());
    [$largo, $treinta] = conConsultas(fn () => $this->getJson('/v1/negocio/ingresos?desde=2026-11-01&hasta=2026-11-30')->assertOk());

    expect($treinta)->toBe($cinco)
        ->and($corto->json('rango.dia_a_dia'))->toHaveCount(5)->and($largo->json('rango.dia_a_dia'))->toHaveCount(30)
        ->and($largo->json('ultimas_semanas'))->toHaveCount(8);
});

it('el surtido: por páginas en orden de nombre y con las categorías en una consulta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    foreach (['Café', 'Arroz', 'Bocadillo'] as $nombre) {
        Surtido::oferta($negocio, 2000, 0, [], Surtido::producto(['name' => $nombre]));
    }
    Sanctum::actingAs($dueno);

    [$todo, $conTres] = conConsultas(fn () => $this->getJson('/v1/negocio/productos')->assertOk()->assertJsonCount(3, 'data')->assertJsonMissingPath('meta'));
    Surtido::oferta($negocio, 2000, 0, [], Surtido::producto(['name' => 'Dulce']));
    [, $conCuatro] = conConsultas(fn () => $this->getJson('/v1/negocio/productos')->assertOk()->assertJsonCount(4, 'data'));
    expect($conCuatro)->toBe($conTres);

    $this->getJson('/v1/negocio/productos?per_page=2&page=1')->assertOk()->assertJsonPath('meta.total', 4)
        ->assertJsonPath('data.0.name', 'Arroz')->assertJsonPath('data.1.name', 'Bocadillo');
    expect(collect($todo->json('data'))->pluck('name')->all())->toBe(['Arroz', 'Bocadillo', 'Café']);
});

it('la bitácora: pagina y por_pagina como antes; con cursor, sin repetir aunque entren filas nuevas', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $anotar = fn (int $i) => DB::table('business_staff_log')->insert([
        'business_id' => $negocio->id, 'user_id' => $dueno->getKey(), 'action' => 'precio', 'method' => 'PUT',
        'path' => "v1/negocio/productos/{$i}", 'status' => 200, 'created_at' => now()->subMinutes(10 - $i),
    ]);
    foreach (range(1, 5) as $i) {
        $anotar($i);
    }
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/equipo/bitacora?pagina=1&por_pagina=5')->assertOk()
        ->assertJsonPath('total', 5)->assertJsonPath('pagina', 1)->assertJsonCount(5, 'data')->assertJsonMissingPath('meta');

    $primera = $this->getJson('/v1/negocio/equipo/bitacora?cursor=&per_page=2')->assertOk()->assertJsonCount(2, 'data');
    $anotar(9);
    $resto = recorrerCursor(fn ($c) => $this->getJson('/v1/negocio/equipo/bitacora?per_page=2&cursor='.urlencode((string) ($c ?: $primera->json('meta.next_cursor')))));
    $vistos = collect([...$primera->json('data'), ...$resto])->pluck('id');
    expect($vistos)->toHaveCount(5)->and($vistos->unique())->toHaveCount(5);
});

it('existencias y movimientos del inventario aceptan la forma común de paginar sin cambiar la de antes', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    foreach (range(1, 3) as $i) {
        Surtido::oferta($negocio, 2000, 5);
    }
    Sanctum::actingAs($dueno);

    $antes = $this->getJson('/v1/negocio/inventario/existencias')->assertOk()->assertJsonMissingPath('meta');
    $this->getJson('/v1/negocio/inventario/existencias?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', $antes->json('total'))->assertJsonPath('totales', $antes->json('totales'));
    $this->getJson('/v1/negocio/inventario/movimientos?per_page=2')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.page', 1)->assertJsonPath('meta.per_page', 2);
});
