<?php

declare(strict_types=1);

use App\Services\PreordenDelChat;
use App\Services\PreordenesVencidas;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2026-12-29): confirmada y sin pagar en 1 hora se anula y el cliente lo sabe.
function preordenQueVence(object $e, int $id, object $prueba): int
{
    $t = [
        'type' => 'preorder', 'preorder_id' => $id, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];
    Sanctum::actingAs($e->vecino);
    $m = (int) $prueba->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($t),
    ])->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    $prueba->postJson('/v1/chats/updateMessage', ['message_id' => $m, 'content' => [...$t, 'status' => 'confirmed']])->assertOk();

    return $m;
}

it('a la hora sin pagar la preorden confirmada se anula, la tarjeta queda y al cliente le llega el aviso', function () {
    $e = Pedidos::armar();
    $vieja = preordenQueVence($e, 1733100000301, $this);
    $nueva = preordenQueVence($e, 1733100000302, $this);
    DB::table('preorders')->where('message_id', $vieja)->update(['confirmed_at' => now()->subMinutes(61)]);
    DB::table('preorders')->where('message_id', $nueva)->update(['confirmed_at' => now()->subMinutes(50)]);

    expect(app(PreordenesVencidas::class)->barrer())->toBe(1);

    $carta = json_decode((string) DB::table('messages')->where('id', $vieja)->value('content'), true);
    expect($carta['status'])->toBe('cancelled')->and($carta['cancelada_por'])->toBe('vencida')
        ->and(DB::table('preorders')->where('message_id', $vieja)->value('status'))->toBe('cancelled')
        ->and(DB::table('preorders')->where('message_id', $nueva)->value('status'))->toBe('pending')
        ->and(DB::table('preorder_events')->where('action', 'vencida')->count())->toBe(1);

    $aviso = DB::table('messages')->where('content', PreordenesVencidas::AVISO)->first();
    expect($aviso)->not->toBeNull()->and((int) $aviso->user_id)->toBe((int) $e->dueno->getKey());

    // Ya anulada, otra pasada no la toca ni repite el aviso.
    expect(app(PreordenesVencidas::class)->barrer())->toBe(0)
        ->and(DB::table('messages')->where('content', PreordenesVencidas::AVISO)->count())->toBe(1);
});

it('la lista de chats dice si hay una preorden abierta y en qué va', function () {
    $e = Pedidos::armar();
    $m = preordenQueVence($e, 1733100000303, $this);

    Sanctum::actingAs($e->dueno);
    $lista = $this->postJson('/v1/chats/user-chats', ['user_id' => $e->dueno->getKey(), 'busines_id' => $e->negocio->id])
        ->assertOk()->json();
    $chat = collect($lista)->first(fn ($c) => ($c['preorden_abierta']['message_id'] ?? null) === $m);
    expect($chat)->not->toBeNull()->and($chat['preorden_abierta']['estado'])->toBe('espera_el_pago');

    DB::table('preorders')->where('message_id', $m)->update(['confirmed_at' => now()->subHours(2)]);
    app(PreordenesVencidas::class)->barrer();
    $lista = $this->postJson('/v1/chats/user-chats', ['user_id' => $e->dueno->getKey(), 'busines_id' => $e->negocio->id])->json();
    expect(collect($lista)->pluck('preorden_abierta')->filter()->all())->toBe([]);
});

// Decisión del dueño (2026-12-29): sin respuesta, aviso a los 15 minutos y anulada a las 2 horas.
function preordenSinRespuesta(object $e, int $id, object $prueba): int
{
    $t = [
        'type' => 'preorder', 'preorder_id' => $id, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 1, 'price' => 3500]],
        'total' => 3500,
    ];
    Sanctum::actingAs($e->vecino);

    return (int) $prueba->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($t),
    ])->assertCreated()->json('data.message_id');
}

it('la pendiente que nadie contesta: recordatorio a los 15 minutos, una sola vez, y a las 2 horas se anula con aviso', function () {
    $e = Pedidos::armar();
    $m = preordenSinRespuesta($e, 1733100000401, $this);
    $recordatorios = fn () => DB::table('preorder_events')->where('action', 'recordatorio')->count();

    // La base pone sola la hora del cambio: se adelanta el reloj en vez de tocar la fecha.
    $this->travel(10)->minutes();
    app(PreordenesVencidas::class)->barrer();
    expect($recordatorios())->toBe(0);

    $this->travel(6)->minutes();
    app(PreordenesVencidas::class)->barrer();
    app(PreordenesVencidas::class)->barrer();
    expect($recordatorios())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->dueno->getKey())->where('type', 'preorden_sin_responder')->count())->toBe(1);

    $this->travel(105)->minutes();
    expect(app(PreordenesVencidas::class)->barrer())->toBe(1);

    $carta = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);
    expect($carta['status'])->toBe('cancelled')->and($carta['cancelada_por'])->toBe('sin_respuesta')
        ->and(DB::table('messages')->where('content', PreordenesVencidas::AVISO_SIN_RESPUESTA)->count())->toBe(1);
});

it('la pendiente de hace más de un día se anula sin avisar: un aviso tan viejo confunde', function () {
    $e = Pedidos::armar();
    $m = preordenSinRespuesta($e, 1733100000402, $this);
    $this->travel(3)->days();

    expect(app(PreordenesVencidas::class)->barrer())->toBe(1)
        ->and(DB::table('preorders')->where('message_id', $m)->value('status'))->toBe('cancelled')
        ->and(DB::table('messages')->where('content', PreordenesVencidas::AVISO_SIN_RESPUESTA)->count())->toBe(0);
});

it('la tienda anula la confirmada sin pagar y al cliente le llega por qué', function () {
    $e = Pedidos::armar();
    $m = preordenQueVence($e, 1733100000403, $this);
    $t = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $m, 'content' => [...$t, 'status' => 'cancelled']])->assertOk();

    $carta = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);
    expect($carta['status'])->toBe('cancelled')->and($carta['cancelada_por'])->toBe('negocio')
        ->and(DB::table('preorders')->where('message_id', $m)->value('status'))->toBe('cancelled')
        ->and(DB::table('messages')->where('content', PreordenDelChat::AVISO_ANULADA_POR_LA_TIENDA)->count())->toBe(1);
});

it('el cliente no puede anular por la tienda la que ya pagó, ni la tienda la pagada', function () {
    $e = Pedidos::armar();
    $m = preordenQueVence($e, 1733100000404, $this);
    DB::table('preorders')->where('message_id', $m)->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    $t = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $m, 'content' => [...$t, 'status' => 'cancelled']])->assertStatus(409);
});

it('la tienda anula la que ella armó y el cliente no ha contestado', function () {
    $e = Pedidos::armar();
    $t = [
        'type' => 'preorder', 'preorder_id' => 1733100000405, 'de' => 'negocio', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 1, 'price' => 3500]],
        'total' => 3500,
    ];
    Sanctum::actingAs($e->dueno);
    $m = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($t),
    ])->assertCreated()->json('data.message_id');
    $t = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);

    $this->postJson('/v1/chats/updateMessage', ['message_id' => $m, 'content' => [...$t, 'status' => 'cancelled']])->assertOk();

    expect(DB::table('preorders')->where('message_id', $m)->value('status'))->toBe('cancelled')
        ->and(DB::table('messages')->where('content', PreordenDelChat::AVISO_ANULADA_POR_LA_TIENDA)->count())->toBe(1);
});
