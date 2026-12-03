<?php

declare(strict_types=1);

use App\Models\Chat\Message;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

// La pareja y la lista de chats se pedían con ids del cuerpo sin compararlos con la sesión.

beforeEach(function () {
    Queue::fake();
    foreach ([1, 2, 3, 4] as $id) {
        Rol::firstOrCreate(['rol_id' => $id], ['name' => 'rol'.$id, 'guard_name' => 'web']);
    }
});

/** @return array{cliente: User, tendero: User, socio: User, ajeno: User, negocio: int, chat: int} */
function conversacionDeMostrador(): array
{
    $negocio = (int) DB::table('business')->insertGetId([
        'name' => 'Tienda del chat', 'qualification' => 0, 'state' => 1,
    ], 'busines_id');
    $duenos = [];
    foreach (['tendero', 'socio'] as $quien) {
        $duenos[$quien] = User::factory()->create(['rol' => 2]);
        $ownerId = DB::table('owner')->insertGetId(['user_id' => $duenos[$quien]->user_id, 'state' => 1], 'owner_id');
        DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $negocio, 'state' => 1]);
    }
    $cliente = User::factory()->create(['rol' => 1]);

    Sanctum::actingAs($cliente);
    $chat = test()->postJson('/v1/chats/send-message', [
        'user_id' => $cliente->user_id,
        'recipient_id' => $duenos['tendero']->user_id,
        'content' => 'Tiene leche deslactosada?',
        'busines_id' => $negocio,
    ])->assertCreated()->json('chat_id');

    return [
        'cliente' => $cliente,
        'tendero' => $duenos['tendero'],
        'socio' => $duenos['socio'],
        'ajeno' => User::factory()->create(['rol' => 1]),
        'negocio' => $negocio,
        'chat' => (int) $chat,
    ];
}

it('nadie lee la conversación de una pareja ajena', function () {
    $c = conversacionDeMostrador();
    Sanctum::actingAs($c['ajeno']);

    $r = $this->postJson('/v1/chats/messages', [
        'user_id' => $c['cliente']->user_id,
        'recipient_id' => $c['tendero']->user_id,
    ]);

    $r->assertForbidden();
    expect($r->getContent())->not->toContain('deslactosada');
});

it('nadie lee una conversación ajena por su número', function () {
    $c = conversacionDeMostrador();
    Sanctum::actingAs($c['ajeno']);

    $r = $this->postJson('/v1/chats/messages', ['chat_id' => $c['chat']]);

    $r->assertForbidden();
    expect($r->getContent())->not->toContain('deslactosada');
});

it('nadie lista los chats de otra cuenta', function () {
    $c = conversacionDeMostrador();
    Sanctum::actingAs($c['ajeno']);

    $r = $this->postJson('/v1/chats/user-chats', ['user_id' => $c['cliente']->user_id]);

    $r->assertForbidden();
    expect($r->getContent())->not->toContain('deslactosada');
});

it('quienes conversan siguen leyendo su chat y su lista', function () {
    $c = conversacionDeMostrador();

    foreach ([[$c['cliente'], $c['tendero']], [$c['tendero'], $c['cliente']]] as [$yo, $otro]) {
        Sanctum::actingAs($yo);
        $this->postJson('/v1/chats/messages', ['user_id' => $yo->user_id, 'recipient_id' => $otro->user_id])
            ->assertOk()->assertJsonPath('chat_id', $c['chat'])->assertJsonCount(1, 'messages');
        $this->postJson('/v1/chats/messages', ['chat_id' => $c['chat']])->assertOk();
        $this->postJson('/v1/chats/user-chats', ['user_id' => $yo->user_id])
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.chat_id', $c['chat']);
    }
});

it('quien también administra el negocio lee el chat del mostrador', function () {
    $c = conversacionDeMostrador();
    Sanctum::actingAs($c['socio']);

    $this->postJson('/v1/chats/messages', ['chat_id' => $c['chat']])
        ->assertOk()->assertJsonPath('chat_id', $c['chat'])->assertJsonCount(1, 'messages');
});

it('nadie cambia el mensaje de otro', function () {
    $c = conversacionDeMostrador();
    $mensaje = Message::where('chat_id', $c['chat'])->firstOrFail();
    Sanctum::actingAs($c['ajeno']);

    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje->message_id, 'content' => ['texto' => 'otro']])
        ->assertForbidden();
    expect($mensaje->fresh()->content)->toBe('Tiene leche deslactosada?');
});

it('el canal en vivo del chat es de quien participa o administra el negocio', function () {
    config(['broadcasting.default' => 'reverb']);
    app(Factory::class)->forgetDrivers();
    require base_path('routes/channels.php');
    $c = conversacionDeMostrador();
    $canal = ['socket_id' => '1234.5678', 'channel_name' => 'private-chat.'.$c['chat']];

    foreach (['cliente' => 200, 'tendero' => 200, 'socio' => 200, 'ajeno' => 403] as $quien => $estado) {
        Sanctum::actingAs($c[$quien]);
        $this->postJson('/broadcasting/auth', $canal)->assertStatus($estado);
    }
});
