<?php

declare(strict_types=1);

use App\Events\AvisosActualizados;
use App\Events\MessageSent;
use App\Events\ReciboDelChat;
use App\Jobs\EnviarAvisoPush;
use App\Models\User;
use App\Services\Push\EntregaDelPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

function conversar(): object
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    $e = (object) compact('dueno', 'negocio', 'vecino');
    $e->escribe = function ($de, $a, string $texto, array $mas = []) {
        Sanctum::actingAs($de);

        return test()->postJson('/v1/chats/send-message', ['recipient_id' => $a->getKey(), 'content' => $texto] + $mas);
    };

    return $e;
}

function administradoraDelChat(User $dueno, array $tiendas): User
{
    Sanctum::actingAs($dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Prueba', 'email' => 'admin-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => $tiendas,
    ])->assertCreated()->json('user_id');
    // Ya puso su clave: la provisional no es lo que se prueba aquí.
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);

    return User::findOrFail($id);
}

function leidoHasta(int $chat, $quien): array
{
    $f = DB::table('chat_participants')->where('chat_id', $chat)->where('user_id', $quien->getKey())->first();

    return [(int) $f->last_delivered_message_id, (int) $f->last_read_message_id];
}

it('la misma clave dos veces guarda un mensaje, un aviso y un push', function () {
    $e = conversar();
    Queue::fake([EnviarAvisoPush::class]);
    $clave = (string) Str::uuid();

    $uno = ($e->escribe)($e->vecino, $e->dueno, 'Hola', ['client_key' => $clave])->assertCreated();
    $dos = ($e->escribe)($e->vecino, $e->dueno, 'Hola', ['client_key' => strtoupper($clave)])->assertCreated();

    expect($dos->json('mensaje.message_id'))->toBe($uno->json('mensaje.message_id'))
        ->and($uno->json('mensaje.client_key'))->toBe($clave)
        ->and($uno->json('data.message_id'))->toBe($uno->json('mensaje.message_id'))
        ->and(DB::table('messages')->where('chat_id', $uno->json('chat_id'))->count())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->dueno->getKey())->count())->toBe(1);
    Queue::assertPushed(EnviarAvisoPush::class, 1);

    // A propósito sí se puede repetir.
    ($e->escribe)($e->vecino, $e->dueno, 'Hola', ['client_key' => (string) Str::uuid()])->assertCreated();
    expect(DB::table('messages')->where('chat_id', $uno->json('chat_id'))->count())->toBe(2);
    ($e->escribe)($e->vecino, $e->dueno, 'Hola', ['client_key' => 'no-es-uuid'])->assertUnprocessable();
});

it('la clave de otra persona no devuelve su mensaje', function () {
    $e = conversar();
    $clave = (string) Str::uuid();
    ($e->escribe)($e->vecino, $e->dueno, 'Privado', ['client_key' => $clave])->assertCreated();

    $otro = Personas::con(1);
    ($e->escribe)($otro, $e->dueno, 'Mío', ['client_key' => $clave])->assertCreated()->assertJsonPath('mensaje.content', 'Mío');
});

it('entregado y visto avanzan, no retroceden y se anuncian', function () {
    $e = conversar();
    $m1 = (int) ($e->escribe)($e->vecino, $e->dueno, 'Uno')->json('mensaje.message_id');
    $r = ($e->escribe)($e->vecino, $e->dueno, 'Dos');
    [$chat, $m2] = [(int) $r->json('chat_id'), (int) $r->json('mensaje.message_id')];
    expect(leidoHasta($chat, $e->dueno))->toBe([0, 0]);

    Event::fake([ReciboDelChat::class]);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/user-chats')->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([$m2, 0]);
    Event::assertDispatched(ReciboDelChat::class, fn ($x) => $x->chatId === $chat && $x->entregadoHasta === $m2 && $x->leidoHasta === 0
        && collect($x->broadcastOn())->map->name->contains("private-negocio.{$e->negocio->id}.panel"));

    $this->postJson("/v1/chats/{$chat}/leido", ['hasta' => $m1])->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([$m2, $m1]);
    $this->postJson("/v1/chats/{$chat}/leido", ['hasta' => $m2 + 5000])->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([$m2, $m2]);

    // El atrasado no baja nada ni se anuncia.
    Event::fake([ReciboDelChat::class]);
    $this->postJson("/v1/chats/{$chat}/leido", ['hasta' => $m1])->assertOk();
    $this->postJson("/v1/chats/{$chat}/entregado", ['hasta' => $m1])->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([$m2, $m2]);
    Event::assertNotDispatched(ReciboDelChat::class);

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/user-chats')->assertJsonPath('0.last_message_id', $m2)
        ->assertJsonPath('0.entregado_hasta', $m2)->assertJsonPath('0.leido_hasta', $m2);
    $tienda = collect($this->postJson('/v1/chats/messages', ['chat_id' => $chat])->json('participants'))->firstWhere('user_id', $e->dueno->getKey());
    expect($tienda['leido_hasta'])->toBe($m2);
});

it('ni un extraño ni soporte marcan visto; la administradora lee por la tienda', function () {
    $e = conversar();
    $r = ($e->escribe)($e->vecino, $e->dueno, 'Hola');
    [$chat, $m] = [(int) $r->json('chat_id'), (int) $r->json('mensaje.message_id')];

    Sanctum::actingAs(Personas::con(1));
    $this->postJson("/v1/chats/{$chat}/leido")->assertForbidden();
    $this->postJson('/v1/chats/999999999/entregado')->assertForbidden();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([0, 0]);

    $admin = administradoraDelChat($e->dueno, [$e->negocio->id]);
    Sanctum::actingAs($admin);
    $antes = DB::table('business_staff_log')->count();
    $this->postJson("/v1/chats/{$chat}/leido", [], ['X-Negocio' => $e->negocio->id])->assertOk();
    expect(leidoHasta($chat, $e->dueno))->toBe([$m, $m])->and(DB::table('business_staff_log')->count())->toBe($antes);
});

it('se cita un mensaje de la misma conversación, y de otra no', function () {
    $e = conversar();
    $m = (int) ($e->escribe)($e->vecino, $e->dueno, '¿Tienen leche?')->json('mensaje.message_id');
    Event::fake([MessageSent::class]);
    ($e->escribe)($e->dueno, $e->vecino, 'Sí', ['reply_to_message_id' => $m])->assertCreated()
        ->assertJsonPath('mensaje.respuesta_a.message_id', $m)->assertJsonPath('mensaje.respuesta_a.texto', '¿Tienen leche?');
    Event::assertDispatched(MessageSent::class, fn ($x) => $x->broadcastWith()['respuesta_a']['message_id'] === $m);

    $ajeno = Personas::con(1);
    ($e->escribe)($ajeno, $e->dueno, 'A ver', ['reply_to_message_id' => $m])->assertUnprocessable();
    ($e->escribe)($ajeno, $e->dueno, 'Hola')->assertCreated();
    ($e->escribe)($ajeno, $e->dueno, 'A ver', ['reply_to_message_id' => $m])->assertUnprocessable();
});

it('cinco mensajes son un solo aviso, y al leerlos se atiende', function () {
    $e = conversar();
    Queue::fake([EnviarAvisoPush::class]);
    foreach (range(1, 5) as $n) {
        $r = ($e->escribe)($e->vecino, $e->dueno, "Mensaje {$n}")->assertCreated();
    }
    $chat = (int) $r->json('chat_id');

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/users/notifications')->assertOk()->assertJsonCount(1, 'notifications')->assertJsonPath('unread', 1)
        ->assertJsonPath('notifications.0.message', 'Mensaje 5')->assertJsonPath('notifications.0.datos.cuantos', 5)
        ->assertJsonPath('notifications.0.atendido', null);
    Queue::assertPushed(EnviarAvisoPush::class, fn ($j) => str_ends_with($j->titulo, '· 5 mensajes') && $j->datos[EntregaDelPush::ETIQUETA] === "chat-{$chat}");

    Event::fake([AvisosActualizados::class]);
    $this->postJson("/v1/chats/{$chat}/leido")->assertOk();
    $this->getJson('/v1/users/notifications')->assertJsonPath('unread', 0)
        ->assertJsonPath('notifications.0.atendido', 'leido')->assertJsonPath('notifications.0.atendido_texto', 'Ya lo leíste');
    Event::assertDispatched(AvisosActualizados::class, fn ($x) => $x->userId === $e->dueno->getKey() && count($x->avisos) === 1);

    // El siguiente ya es otro aviso.
    ($e->escribe)($e->vecino, $e->dueno, 'Otro')->assertCreated();
    expect(DB::table('notifications')->where('user_id', $e->dueno->getKey())->count())->toBe(2);
});
