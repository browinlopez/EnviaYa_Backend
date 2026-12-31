<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Chat\ChatParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

function chatDeTiendaYVecino(Pedidos $e): int
{
    $chat = (int) DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $e->negocio->id]);
    foreach ([$e->vecino, $e->dueno] as $quien) {
        ChatParticipant::create(['chat_id' => $chat, 'user_id' => $quien->user_id, 'role_id' => $quien->rol, 'joined_at' => now()]);
    }

    return $chat;
}

it('la central escribe como soporte: queda con su cuenta, etiquetado y avisa a los dos', function () {
    $e = Pedidos::armar();
    $chat = chatDeTiendaYVecino($e);
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);

    $this->postJson("/v1/admin/chats/{$chat}/soporte", ['content' => '  Ya revisamos tu pedido.  '])
        ->assertCreated()
        ->assertJsonPath('data.content', "Soporte VeciPa'Ya: Ya revisamos tu pedido.");

    $fila = DB::table('messages')->where('chat_id', $chat)->first();
    expect((int) $fila->user_id)->toBe((int) $admin->getKey())
        ->and($fila->content)->toBe("Soporte VeciPa'Ya: Ya revisamos tu pedido.")
        ->and(DB::table('notifications')->where('type', 'mensaje_nuevo')->whereIn('user_id', [$e->vecino->getKey(), $e->dueno->getKey()])->count())->toBe(2);

    $this->getJson("/v1/admin/chats/{$chat}/messages")->assertOk();
});

it('escribir en un chat exige gestionar chats, texto y una conversación que exista', function () {
    $e = Pedidos::armar();
    $chat = chatDeTiendaYVecino($e);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/chats/{$chat}/soporte", ['content' => ''])->assertStatus(422)->assertJsonValidationErrors(['content']);
    $this->postJson('/v1/admin/chats/999999/soporte', ['content' => 'Hola'])->assertNotFound();

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->postJson("/v1/admin/chats/{$chat}/soporte", ['content' => 'Hola'])->assertForbidden();

    Sanctum::actingAs($e->vecino);
    $this->postJson("/v1/admin/chats/{$chat}/soporte", ['content' => 'Hola'])->assertForbidden();

    expect(DB::table('messages')->where('chat_id', $chat)->count())->toBe(0);
});

it('soporte reenvía el mismo mensaje y sigue siendo uno solo', function () {
    $e = Pedidos::armar();
    $chat = chatDeTiendaYVecino($e);
    Sanctum::actingAs(Personas::con(4));
    $envio = ['content' => 'Ya lo revisamos.', 'client_key' => (string) Str::uuid()];

    $uno = $this->postJson("/v1/admin/chats/{$chat}/soporte", $envio)->assertCreated()->json('data.id');
    $avisos = DB::table('notifications')->count();
    $this->postJson("/v1/admin/chats/{$chat}/soporte", $envio)->assertCreated()->assertJsonPath('data.id', $uno);

    expect(DB::table('messages')->where('chat_id', $chat)->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe($avisos);
});
