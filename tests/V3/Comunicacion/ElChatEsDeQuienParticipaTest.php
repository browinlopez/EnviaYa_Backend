<?php

declare(strict_types=1);

use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Contracts\Broadcasting\Factory;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// La pareja y la lista de chats se pedían con ids del cuerpo sin compararlos con la sesión.

/** @return array{0: User, 1: User, 2: User, 3: int} */
function chatDeMostradorV3(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $socio = Tiendas::cuenta('Socia Prueba');
    app(DuenosDelNegocio::class)->vincular((int) $socio->getKey(), (int) $negocio->getKey());
    $vecino = Personas::con(1);

    Sanctum::actingAs($vecino);
    $chat = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey(), 'content' => '¿Tiene leche deslactosada?',
    ])->assertCreated()->json('chat_id');

    return [$vecino, $dueno, $socio->fresh(), $chat];
}

it('nadie lee la conversación de una pareja ajena ni la lista de otro', function () {
    [$vecino, $dueno] = chatDeMostradorV3();
    Sanctum::actingAs(Personas::con(1));

    $pareja = $this->postJson('/v1/chats/messages', ['user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey()]);
    $lista = $this->postJson('/v1/chats/user-chats', ['user_id' => $vecino->getKey()]);

    $pareja->assertForbidden();
    $lista->assertForbidden();
    expect($pareja->getContent().$lista->getContent())->not->toContain('deslactosada');
});

it('nadie lee una conversación ajena por su número ni cambia el mensaje de otro', function () {
    [, , , $chat] = chatDeMostradorV3();
    $mensaje = Message::where('chat_id', $chat)->firstOrFail();
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/chats/messages', ['chat_id' => $chat]);
    $r->assertForbidden();
    expect($r->getContent())->not->toContain('deslactosada');

    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje->getKey(), 'content' => ['texto' => 'otro']])
        ->assertForbidden();
    expect($mensaje->fresh()->content)->toBe('¿Tiene leche deslactosada?');
});

it('quienes conversan siguen leyendo, y quien también administra la tienda lee su chat', function () {
    [$vecino, $dueno, $socio, $chat] = chatDeMostradorV3();

    Sanctum::actingAs($vecino);
    $this->postJson('/v1/chats/messages', ['user_id' => $vecino->getKey(), 'recipient_id' => $dueno->getKey()])
        ->assertOk()->assertJsonPath('chat_id', $chat)->assertJsonCount(1, 'messages');
    $this->postJson('/v1/chats/user-chats', ['user_id' => $vecino->getKey()])->assertOk()->assertJsonPath('0.chat_id', $chat);

    Sanctum::actingAs($socio);
    $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk()->assertJsonCount(1, 'messages');
});

it('el canal en vivo del chat es de quien participa o administra la tienda', function () {
    config(['broadcasting.default' => 'reverb']);
    app(Factory::class)->forgetDrivers();
    require base_path('routes/channels.php');
    [$vecino, $dueno, $socio, $chat] = chatDeMostradorV3();
    $canal = ['socket_id' => '1234.5678', 'channel_name' => 'private-chat.'.$chat];

    foreach ([[$vecino, 200], [$dueno, 200], [$socio, 200], [Personas::con(1), 403]] as [$quien, $estado]) {
        Sanctum::actingAs($quien);
        $this->postJson('/broadcasting/auth', $canal)->assertStatus($estado);
    }
});
