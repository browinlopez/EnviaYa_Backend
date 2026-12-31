<?php

declare(strict_types=1);

use App\Http\Resources\Chat\ParticipanteDeLaListaResource;
use App\Http\Resources\Chat\ParticipanteDelChatResource;
use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use Illuminate\Http\Request;
use Tests\V3\Identidad\Personas;

// La lista de chats y la conversación publican al participante distinto: no se pueden unir.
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

it('la lista manda cinco campos mas del participante que la conversacion', function () {
    $chat = unChatConDosPersonasV3();
    $req = Request::create('/v1/chats/user-chats', 'POST');

    $participante = $chat->participants->first();

    $enLaConversacion = (new ParticipanteDelChatResource($participante))->toArray($req);
    $enLaLista = (new ParticipanteDeLaListaResource($participante))->toArray($req);

    $soloEnLaLista = array_values(array_diff(
        array_keys($enLaLista), array_keys($enLaConversacion),
    ));
    sort($soloEnLaLista);

    expect($soloEnLaLista)->toBe([
        'address', 'email', 'phone', 'qualification', 'state',
    ]);

    // Los recibos de la lista van en el chat, no repetidos en cada participante.
    expect(array_values(array_diff(array_keys($enLaConversacion), array_keys($enLaLista))))->toBe(['entregado_hasta', 'leido_hasta']);
});

it('los tres campos personales LLEVAN DATO, no son claves vacias', function () {
    $chat = unChatConDosPersonasV3();
    $req = Request::create('/v1/chats/user-chats', 'POST');

    $comprador = $chat->participants->first(
        fn (ChatParticipant $p) => (int) $p->role_id === 1,
    );

    expect($comprador)->not->toBeNull();

    $enLaLista = (new ParticipanteDeLaListaResource($comprador))->toArray($req);

    expect($enLaLista['email'])->toBe('quien.compra@ejemplo.com');
    expect($enLaLista['phone'])->toBe('3001234567');
    expect($enLaLista['address'])->toBe('Carrera 1 # 2-3, apto 401');

    // Y que la otra forma NO los manda, que es la contrapartida.
    $enLaConversacion = (new ParticipanteDelChatResource($comprador))->toArray($req);

    expect($enLaConversacion)->not->toHaveKey('email');
    expect($enLaConversacion)->not->toHaveKey('phone');
    expect($enLaConversacion)->not->toHaveKey('address');

    // Lo que SÍ comparten: el nombre, que es lo que la pantalla pinta.
    expect($enLaConversacion['name'])->toBe($enLaLista['name']);
});
