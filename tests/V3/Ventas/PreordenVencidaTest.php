<?php

declare(strict_types=1);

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
