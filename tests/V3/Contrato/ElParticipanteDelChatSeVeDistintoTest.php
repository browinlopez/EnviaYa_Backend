<?php

declare(strict_types=1);

use App\Http\Resources\Chat\ParticipanteDeLaListaResource;
use App\Http\Resources\Chat\ParticipanteDelChatResource;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Ni la lista ni la conversación entregan el correo, el teléfono o la dirección de nadie.
function unChatConDosPersonasV3(): Chat
{
    $comprador = Personas::con(1);
    $comprador->forceFill([
        'email' => 'quien.compra@ejemplo.com',
        'phone' => '3001234567',
        'address' => 'Carrera 1 # 2-3, apto 401',
    ])->save();

    $tendero = Personas::con(2);

    $chat = Chat::create(['type' => 'private']);

    foreach ([$comprador->fresh(), $tendero] as $u) {
        ChatParticipant::create([
            'chat_id' => $chat->chat_id,
            'user_id' => $u->user_id,
            'role_id' => $u->rol,
            'joined_at' => now(),
        ]);
    }

    return $chat->load('participants.user');
}

it('la lista solo dice quién es, y la conversación suma los recibos', function () {
    $participante = unChatConDosPersonasV3()->participants->first();
    $req = Request::create('/v1/chats/user-chats', 'POST');

    expect(array_keys((new ParticipanteDeLaListaResource($participante))->toArray($req)))
        ->toBe(['user_id', 'name', 'role_id', 'joined_at']);
    expect(array_keys((new ParticipanteDelChatResource($participante))->toArray($req)))
        ->toBe(['user_id', 'name', 'role_id', 'joined_at', 'entregado_hasta', 'leido_hasta']);
});

it('pedir las conversaciones no entrega los datos de contacto de nadie', function () {
    $chat = unChatConDosPersonasV3();
    $tendero = $chat->participants->firstWhere('role_id', 2)->user;
    $comprador = $chat->participants->firstWhere('role_id', 1)->user;
    Sanctum::actingAs($tendero);

    foreach ([[], ['per_page' => 20]] as $pagina) {
        $respuesta = $this->postJson('/v1/chats/user-chats', ['user_id' => $tendero->user_id] + $pagina)->assertOk();

        expect($respuesta->getContent())
            ->toContain($comprador->name)
            ->not->toContain('quien.compra@ejemplo.com')
            ->not->toContain('3001234567')
            ->not->toContain('Carrera 1 # 2-3');
    }
});
