<?php

declare(strict_types=1);

use App\Events\AvisoDeLaTienda;
use App\Events\MessageSent;
use App\Models\User;
use App\Services\Avisos;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// La administradora atiende la tienda: sin estos canales no le suenan los pedidos ni se mueve la torre.

function administradoraDeLaTienda(Pedidos $e): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Canales', 'email' => 'admin-canales-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');

    return User::findOrFail($id);
}

function canalesEnVivo(): void
{
    config(['broadcasting.default' => 'reverb']);
    app(Factory::class)->forgetDrivers();
    require base_path('routes/channels.php');
}

it('la administradora activa escucha la tienda, la torre, sus pedidos y sus chats; la inactiva no', function () {
    canalesEnVivo();
    $e = Pedidos::armar();
    $activa = administradoraDeLaTienda($e);
    $inactiva = administradoraDeLaTienda($e);
    DB::table('business_memberships')->where('user_id', $inactiva->id)->update(['is_active' => false]);

    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->vecino);
    $chat = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(), 'content' => '¿Hay pan?',
    ])->assertCreated()->json('chat_id');

    $tienda = 'private-business.'.$e->negocio->id;
    $torre = 'private-negocio.'.$e->negocio->id.'.torre';
    $orden = 'private-order.'.$pedido;
    $conversacion = 'private-chat.'.$chat;
    $otro = Personas::con(1);

    $casos = [
        [$e->dueno, $tienda, 200], [$activa, $tienda, 200], [$inactiva, $tienda, 403], [$e->domi, $tienda, 200], [$otro, $tienda, 403],
        [$e->dueno, $torre, 200], [$activa, $torre, 200], [$inactiva, $torre, 403], [$e->domi, $torre, 403], [$otro, $torre, 403],
        [$activa, $orden, 200], [$inactiva, $orden, 403], [$otro, $orden, 403],
        [$activa, $conversacion, 200], [$inactiva, $conversacion, 403], [$otro, $conversacion, 403],
    ];

    foreach ($casos as $i => [$quien, $canal, $estado]) {
        Sanctum::actingAs(User::findOrFail($quien->getKey()));
        $r = $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $canal]);
        expect([$i, $canal, $r->status()])->toBe([$i, $canal, $estado]);
    }
});

it('la administradora de otra tienda no escucha esta', function () {
    canalesEnVivo();
    $e = Pedidos::armar();
    $ajena = administradoraDeLaTienda(Pedidos::armar());

    Sanctum::actingAs($ajena);
    foreach (['private-business.'.$e->negocio->id, 'private-negocio.'.$e->negocio->id.'.torre'] as $canal) {
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $canal])->assertForbidden();
    }
});

it('el chat de la tienda sale por su canal del panel, que oye la administradora activa', function () {
    canalesEnVivo();
    Event::fake([MessageSent::class, AvisoDeLaTienda::class]);
    $e = Pedidos::armar();
    $activa = administradoraDeLaTienda($e);

    Sanctum::actingAs($e->vecino);
    $chat = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(), 'content' => '¿Hay pan?',
    ])->assertCreated()->json('chat_id');

    $panel = 'private-negocio.'.$e->negocio->id.'.panel';
    Event::assertDispatched(MessageSent::class, fn (MessageSent $m) => (int) $m->message->chat_id === $chat
        && in_array($panel, array_map('strval', $m->broadcastOn()), true)
        && $m->broadcastWith()['business_id'] === (int) $e->negocio->id);
    Event::assertDispatched(AvisoDeLaTienda::class, fn (AvisoDeLaTienda $a) => $a->aviso->tipo === 'mensaje_nuevo'
        && (string) $a->broadcastOn() === $panel);

    foreach ([[$e->dueno, 200], [$activa, 200]] as [$quien, $estado]) {
        Sanctum::actingAs(User::findOrFail($quien->getKey()));
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $panel])->assertStatus($estado);
    }
});

it('el canal del panel no lo oyen la administradora inactiva, la de otra tienda, el domiciliario ni el cliente', function () {
    canalesEnVivo();
    $e = Pedidos::armar();
    $inactiva = administradoraDeLaTienda($e);
    DB::table('business_memberships')->where('user_id', $inactiva->id)->update(['is_active' => false]);
    $ajena = administradoraDeLaTienda(Pedidos::armar());
    $panel = 'private-negocio.'.$e->negocio->id.'.panel';

    foreach ([$inactiva, $ajena, $e->domi, $e->vecino, Personas::con(1)] as $i => $quien) {
        Sanctum::actingAs(User::findOrFail($quien->getKey()));
        $r = $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $panel]);
        expect([$i, $r->status()])->toBe([$i, 403]);
    }
});

it('al panel van los avisos de la tienda y nunca los personales del dueño', function () {
    Event::fake([AvisoDeLaTienda::class]);
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $dueno = (int) $e->dueno->getKey();

    // Lo personal: su compra, su visita y un chat como cliente de otra tienda.
    Avisos::para($dueno, 'pedido_aceptado', 'Tu pedido fue aceptado', ['business_id' => $otra->negocio->id]);
    Avisos::para($dueno, 'visita_por_autorizar', '¿Dejas entrar a alguien?', ['business_id' => $e->negocio->id]);
    Avisos::para($dueno, 'mensaje_nuevo', 'Hola', ['business_id' => $otra->negocio->id]);
    Event::assertNotDispatched(AvisoDeLaTienda::class);

    Avisos::para($dueno, 'inventario_resumen', 'Revisa tu inventario', ['business_id' => $e->negocio->id]);
    Event::assertDispatched(AvisoDeLaTienda::class, fn (AvisoDeLaTienda $a) => $a->negocioId === (int) $e->negocio->id
        && $a->aviso->tipo === 'inventario_resumen');
    Event::assertDispatchedTimes(AvisoDeLaTienda::class, 1);
});
