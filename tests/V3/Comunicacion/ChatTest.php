<?php

declare(strict_types=1);

use App\Events\MessageSent;
use App\Models\Chat\Message;
use App\Models\Seguridad\ChatReport;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el vecino le escribe a la tienda: un chat, dos participantes, la lista con no leídos y el aviso', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecino = Personas::con(1);

    Sanctum::actingAs($vecino);
    $enviar = fn (string $texto) => $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => $texto,
    ])->assertCreated();
    $chat = (int) $enviar('¿Tiene leche?')->json('chat_id');
    $enviar('¿Y pan?')->assertJsonPath('chat_id', $chat)->assertJsonPath('data.user_id', $vecino->getKey());

    expect(DB::table('chats')->where('id', $chat)->value('business_id'))->toBe($negocio->id)
        ->and(DB::table('chat_participants')->where('chat_id', $chat)->pluck('user_id')->sort()->values()->all())
        ->toEqual(collect([$vecino->getKey(), $dueno->getKey()])->sort()->values()->all())
        ->and(DB::table('messages')->where('chat_id', $chat)->count())->toBe(2)
        ->and(DB::table('notifications')->where('user_id', $dueno->getKey())->where('type', 'mensaje_nuevo')->count())->toBe(2);

    Sanctum::actingAs($dueno);
    $this->postJson('/v1/chats/user-chats', ['user_id' => $dueno->getKey()])->assertOk()
        ->assertJsonPath('0.chat_id', $chat)->assertJsonPath('0.unread_count', 2);

    // Abrirla la deja leída, también los avisos de «mensaje nuevo» de ese chat.
    $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk()
        ->assertJsonPath('chat_id', $chat)->assertJsonCount(2, 'messages')->assertJsonCount(2, 'participants');
    $this->postJson('/v1/chats/user-chats', ['user_id' => $dueno->getKey()])->assertJsonPath('0.unread_count', 0);
    expect(DB::table('notifications')->where('user_id', $dueno->getKey())->where('is_read', false)->count())->toBe(0);

    // El canal en vivo va al chat, al teléfono del otro y al panel de la tienda.
    $evento = new MessageSent(Message::where('chat_id', $chat)->firstOrFail());
    expect(collect($evento->broadcastOn())->map->name->all())
        ->toBe(["private-chat.{$chat}", 'private-App.Models.User.'.$dueno->getKey(), "private-negocio.{$negocio->id}.panel"])
        ->and($evento->broadcastWith()['message_id'])->toBeInt();
});

it('la lista de chats muestra el último mensaje y ordena por él, no por el primero', function () {
    [$dueno] = Tiendas::conDueno();
    [$otroDueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $escribir = fn ($a, string $texto) => (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $a->getKey(), 'content' => $texto,
    ])->assertCreated()->json('chat_id');

    $viejo = $escribir($dueno, 'Primero');
    $nuevo = $escribir($otroDueno, 'Del medio');
    $escribir($dueno, 'Último');
    // El primero del chat viejo, más temprano: con el orden de la relación ganaba él.
    DB::table('messages')->where('chat_id', $viejo)->where('content', 'Primero')->update(['created_at' => now()->subHour()]);
    DB::table('messages')->where('chat_id', $nuevo)->update(['created_at' => now()->subMinutes(30)]);

    $this->postJson('/v1/chats/user-chats', ['user_id' => $vecino->getKey()])->assertOk()
        ->assertJsonPath('0.chat_id', $viejo)->assertJsonPath('0.last_message', 'Último')
        ->assertJsonPath('1.chat_id', $nuevo)->assertJsonPath('1.last_message', 'Del medio');
});

it('quien no está en la conversación no la lee ni escribe en nombre de otro', function () {
    [$dueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => 'Hola',
    ])->json('chat_id');

    $extrano = Personas::con(1);
    Sanctum::actingAs($extrano);
    $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertForbidden();
    $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => 'Suplantado',
    ])->assertForbidden();
    $this->postJson('/v1/chats/user-chats', ['user_id' => $extrano->getKey()])->assertOk()->assertJsonCount(0);
    expect(DB::table('messages')->where('chat_id', $chat)->count())->toBe(1);
});

it('el panel lista los chats con sus participantes y lee los mensajes', function () {
    [$dueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => 'Hola',
    ])->json('chat_id');

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/chats')->assertOk()->json())->firstWhere('chat_id', $chat);
    expect($fila['messages_count'])->toBe(1)->and($fila['last_message'])->toBe('Hola')
        ->and(collect($fila['participants'])->pluck('rol', 'user_id')->all())
        ->toEqual([$vecino->getKey() => 1, $dueno->getKey() => 2]);

    $this->getJson("/v1/admin/chats/{$chat}/messages")->assertOk()
        ->assertJsonPath('0.content', 'Hola')->assertJsonPath('0.role_id', 1)->assertJsonPath('0.user_id', $vecino->getKey());
    $this->getJson('/v1/admin/chats/999999999/messages')->assertNotFound();
});

it('la tienda denuncia al comprador del chat: motivo en inglés en la V3, en español en la API, y nadie ajeno', function () {
    [$dueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => 'Pague o verá',
    ])->json('chat_id');

    Sanctum::actingAs($dueno);
    $id = (int) $this->postJson("/v1/negocio/chats/{$chat}/reportes", ['reason' => 'extorsion', 'description' => 'Amenaza'])
        ->assertCreated()->json('id');

    $fila = DB::table('chat_reports')->where('id', $id)->first();
    expect($fila->reason)->toBe('extortion')->and($fila->status)->toBe(0)
        ->and($fila->reported_user_id)->toBe($vecino->getKey())
        ->and(json_decode($fila->evidence, true)[0]['texto'])->toBe('Pague o verá')
        ->and(ChatReport::find($id)->toArray())->toMatchArray(['reason' => 'extorsion', 'state' => 0]);

    // Repetirlo enseguida completa el mismo reporte.
    $this->postJson("/v1/negocio/chats/{$chat}/reportes", ['reason' => 'amenazas'])->assertOk()->assertJsonPath('id', $id);
    expect(DB::table('chat_reports')->where('id', $id)->value('reason'))->toBe('threats');
    $this->postJson("/v1/negocio/chats/{$chat}/reportes", ['reason' => 'fraud'])->assertUnprocessable();

    [$otro] = Tiendas::conDueno();
    Sanctum::actingAs($otro);
    $this->postJson("/v1/negocio/chats/{$chat}/reportes", ['reason' => 'otro'])->assertForbidden();
});
