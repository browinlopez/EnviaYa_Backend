<?php

declare(strict_types=1);

use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('la lista dice con quién se habla aunque ya no esté entre los participantes', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecino = Personas::con(1);

    Sanctum::actingAs($vecino);
    $this->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => '¿Tiene leche?',
    ])->assertCreated();

    Sanctum::actingAs($dueno);
    $this->postJson('/v1/chats/user-chats', ['user_id' => $dueno->getKey()])->assertOk()
        ->assertJsonPath('0.contacto.user_id', $vecino->getKey())
        ->assertJsonPath('0.contacto.name', $vecino->name);

    // Un chat viejo donde el cliente escribió pero ya no figura: la lista decía «Desconocido».
    $viejo = Chat::create(['type' => 'private', 'busines_id' => $negocio->id]);
    ChatParticipant::create(['chat_id' => $viejo->chat_id, 'user_id' => $dueno->getKey(), 'role_id' => $dueno->rol, 'joined_at' => now()]);
    Message::create([
        'chat_id' => $viejo->chat_id, 'user_id' => $vecino->getKey(), 'role_id' => $vecino->rol,
        'content' => 'Me manda arroz', 'created_at' => now()->addMinute(),
    ]);

    $this->postJson('/v1/chats/user-chats', ['user_id' => $dueno->getKey()])->assertOk()
        ->assertJsonPath('0.chat_id', $viejo->chat_id)
        ->assertJsonCount(1, '0.participants')
        ->assertJsonPath('0.contacto.user_id', $vecino->getKey())
        ->assertJsonPath('0.contacto.name', $vecino->name)
        ->assertJsonPath('0.contacto.role_id', 1);
});
