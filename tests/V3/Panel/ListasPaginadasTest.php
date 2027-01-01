<?php

declare(strict_types=1);

// Las listas del panel paginan cuando se les pide; sin pedirlo responden igual que antes, con tope.

use App\Support\PaginaOpcional;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

/** Una conversación de tres mensajes entre un vecino y una tienda. */
function chatDeTresMensajes(): int
{
    [$dueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = 0;

    foreach (['uno', 'dos', 'tres'] as $texto) {
        $chat = (int) test()->postJson('/v1/chats/send-message', [
            'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => $texto,
        ])->json('chat_id');
    }

    return $chat;
}

it('los chats: sin página la lista de siempre, con página data y meta', function () {
    chatDeTresMensajes();
    chatDeTresMensajes();
    Sanctum::actingAs(Personas::con(4));

    expect(array_is_list($this->getJson('/v1/admin/chats')->assertOk()->json()))->toBeTrue();

    $r = $this->getJson('/v1/admin/chats?page=1&per_page=1')->assertOk();
    expect($r->json('data'))->toHaveCount(1)
        ->and($r->json('meta.total'))->toBeGreaterThanOrEqual(2)
        ->and($r->json('meta.last_page'))->toBe($r->json('meta.total'))
        ->and($r->json('data.0'))->toHaveKeys(['chat_id', 'participants', 'last_message', 'messages_count']);
});

it('los mensajes de un chat se piden por página sin cambiar el orden', function () {
    $chat = chatDeTresMensajes();
    Sanctum::actingAs(Personas::con(4));

    expect(collect($this->getJson("/v1/admin/chats/{$chat}/messages")->assertOk()->json())->pluck('content')->all())
        ->toBe(['uno', 'dos', 'tres']);

    $r = $this->getJson("/v1/admin/chats/{$chat}/messages?page=2&per_page=2")->assertOk();
    expect(collect($r->json('data'))->pluck('content')->all())->toBe(['tres'])
        ->and($r->json('meta'))->toBe(['page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
});

it('negocios, cupones y PQRS agregan meta solo cuando se pide página', function () {
    Tiendas::crear();
    Tiendas::crear();
    Sanctum::actingAs(Personas::con(4));

    expect(array_is_list($this->getJson('/v1/admin/businesses')->assertOk()->json()))->toBeTrue();
    $r = $this->getJson('/v1/admin/businesses?page=1&per_page=1')->assertOk();
    expect($r->json('data'))->toHaveCount(1)->and($r->json('meta.total'))->toBeGreaterThanOrEqual(2);

    expect($this->getJson('/v1/admin/marketing/coupons?per_page=5')->assertOk()->json())->toHaveKeys(['data', 'meta']);

    expect($this->getJson('/v1/admin/pqrs')->assertOk()->json())->not->toHaveKey('meta');
    expect($this->getJson('/v1/admin/pqrs?page=1')->assertOk()->json())->toHaveKeys(['data', 'summary', 'meta']);
});

it('sin página las filas paran en el tope', function () {
    $q = DB::table('users')->orderBy('id');
    $total = (clone $q)->count();

    [$filas, $meta] = PaginaOpcional::filas(Request::create('/'), $q, 1);
    expect($filas)->toHaveCount(min(1, $total))->and($meta)->toBeNull();

    [$filas, $meta] = PaginaOpcional::filas(Request::create('/', 'GET', ['per_page' => 500]), DB::table('users'));
    expect($meta['per_page'])->toBe(200)->and($meta['total'])->toBe($total);
});
