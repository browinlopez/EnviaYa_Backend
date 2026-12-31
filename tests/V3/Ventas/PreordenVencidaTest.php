<?php

declare(strict_types=1);

use App\Events\MessageSent;
use App\Models\Chat\Message;
use App\Services\PreordenDelChat;
use App\Services\PreordenesVencidas;
use App\Support\AvisoDelSistema;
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

    // Dice cuál se anuló: bajo la otra preorden vigente parecía que era esa.
    $texto = 'Tu pedido de $7.000 (Arroz ×2) se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';
    $aviso = DB::table('messages')->where('content', $texto)->first();
    expect($aviso)->not->toBeNull()->and((int) $aviso->user_id)->toBe((int) $e->dueno->getKey());

    // Ya anulada, otra pasada no la toca ni repite el aviso.
    expect(app(PreordenesVencidas::class)->barrer())->toBe(0)
        ->and(DB::table('messages')->where('content', $texto)->count())->toBe(1);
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
    expect(app(PreordenesVencidas::class)->barrer())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'preorden_sin_responder')->value('attended_as'))->toBe('cancelado');

    $carta = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);
    expect($carta['status'])->toBe('cancelled')->and($carta['cancelada_por'])->toBe('sin_respuesta')
        ->and(DB::table('messages')->where('content', 'like', 'El pedido de $3.500 (Arroz) se anuló porque pasaron 2 horas%')->count())->toBe(1);
});

it('la pendiente de hace más de un día se anula sin avisar: un aviso tan viejo confunde', function () {
    $e = Pedidos::armar();
    $m = preordenSinRespuesta($e, 1733100000402, $this);
    $this->travel(3)->days();

    expect(app(PreordenesVencidas::class)->barrer())->toBe(1)
        ->and(DB::table('preorders')->where('message_id', $m)->value('status'))->toBe('cancelled')
        ->and(DB::table('messages')->where('content', 'like', '%pasaron 2 horas sin respuesta%')->count())->toBe(0);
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

it('el chat marca el aviso automático como del sistema, también los de antes sin el pedido', function () {
    $e = Pedidos::armar();
    $vieja = preordenQueVence($e, 1733100000306, $this);
    DB::table('preorders')->where('message_id', $vieja)->update(['confirmed_at' => now()->subMinutes(61)]);
    app(PreordenesVencidas::class)->barrer();

    Sanctum::actingAs($e->dueno);
    $mensajes = collect($this->postJson('/v1/chats/messages', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
    ])->assertOk()->json('messages'));
    $aviso = $mensajes->first(fn ($m) => str_contains((string) $m['content'], 'pasó 1 hora sin pagar'));

    $enVivo = (new MessageSent(Message::findOrFail($aviso['message_id'])))->broadcastWith();

    expect($aviso['sistema'])->toBeTrue()->and($enVivo['sistema'])->toBeTrue()
        ->and($mensajes->where('sistema', false)->count())->toBe($mensajes->count() - 1)
        ->and(AvisoDelSistema::es('Tu pedido se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.'))->toBeTrue()
        ->and(AvisoDelSistema::es('Este pedido se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.'))->toBeTrue()
        ->and(AvisoDelSistema::es('Tu pedido llega en 10 minutos'))->toBeFalse();
});

it('el aviso nombra dos productos y cuenta el resto; lo que va al peso no lleva «×»', function () {
    $tarjeta = ['total' => 30500, 'items' => [
        ['name' => 'Carne molida', 'quantity' => 1, 'pedido_por' => 'valor'],
        ['name' => 'Arroz', 'quantity' => 2],
        ['name' => 'Papa', 'quantity' => 1],
    ]];

    expect(AvisoDelSistema::sinRespuesta($tarjeta))
        ->toBe('El pedido de $30.500 (Carne molida, Arroz ×2 y 1 más) se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.')
        ->and(AvisoDelSistema::sinPagar([]))->toBe('Tu pedido se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.');
});

// Decisión del dueño (2026-12-30): «Tu pedido… escríbenos» es del cliente; la tienda lee el suyo.
it('la tienda lee el aviso de anulación en su voz y el cliente en la suya, sin cambiar lo guardado', function () {
    $e = Pedidos::armar();
    $m = preordenQueVence($e, 1733100000307, $this);
    DB::table('preorders')->where('message_id', $m)->update(['confirmed_at' => now()->subMinutes(61)]);
    app(PreordenesVencidas::class)->barrer();
    $nombre = explode(' ', trim((string) $e->vecino->name))[0];
    $delCliente = 'Tu pedido de $7.000 (Arroz ×2) se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';
    $deLaTienda = "El pedido de {$nombre} de \$7.000 (Arroz ×2) se anuló: pasó 1 hora sin pagar.";
    $leer = function ($quien, $otro) {
        Sanctum::actingAs($quien);
        $mensajes = collect(test()->postJson('/v1/chats/messages', [
            'user_id' => $quien->getKey(), 'recipient_id' => $otro->getKey(),
        ])->assertOk()->json('messages'));
        $lista = test()->postJson('/v1/chats/user-chats', ['user_id' => $quien->getKey()])->assertOk()->json();

        return [$mensajes->firstWhere('sistema', true)['content'] ?? null, $lista[0]['last_message'] ?? null];
    };

    expect($leer($e->dueno, $e->vecino))->toBe([$deLaTienda, $deLaTienda])
        ->and($leer($e->vecino, $e->dueno))->toBe([$delCliente, $delCliente])
        ->and(DB::table('messages')->where('content', $delCliente)->count())->toBe(1);

    $aviso = Message::where('content', $delCliente)->firstOrFail();
    $enVivo = (new MessageSent($aviso))->broadcastWith();
    expect($enVivo['content'])->toBe($delCliente)->and($enVivo['para_la_tienda'])->toBe($deLaTienda);

    // Los de antes no decían el pedido; los que nadie respondió, tampoco el motivo de la tienda.
    expect(AvisoDelSistema::paraLaTienda('Tu pedido se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.', $aviso->chat_id))
        ->toBe("El pedido de {$nombre} se anuló: pasó 1 hora sin pagar.")
        ->and(AvisoDelSistema::paraLaTienda('Este pedido se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.', $aviso->chat_id))
        ->toBe("El pedido de {$nombre} se anuló: nadie respondió en 2 horas.")
        ->and(AvisoDelSistema::paraLaTienda(AvisoDelSistema::sinRespuesta(['total' => 29200, 'items' => [['name' => 'Arroz', 'quantity' => 1]]]), $aviso->chat_id))
        ->toBe("El pedido de {$nombre} de \$29.200 (Arroz) se anuló: nadie respondió en 2 horas.")
        ->and(AvisoDelSistema::paraLaTienda('Hola', $aviso->chat_id))->toBeNull()
        ->and($enVivo['sistema'])->toBeTrue();
});

it('al confirmarla, el recordatorio deja de estar pendiente', function () {
    $e = Pedidos::armar();
    $m = preordenSinRespuesta($e, 1733100000409, $this);
    $this->travel(16)->minutes();
    app(PreordenesVencidas::class)->barrer();
    $quedo = fn () => DB::table('notifications')->where('type', 'preorden_sin_responder')->value('attended_as');
    expect($quedo())->toBeNull();

    Sanctum::actingAs($e->dueno);
    $t = json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $m, 'content' => [...$t, 'status' => 'confirmed']])->assertOk();
    expect($quedo())->toBe('respondido');
});
