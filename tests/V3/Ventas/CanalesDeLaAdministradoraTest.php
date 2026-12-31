<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\Facades\DB;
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

it('la administradora activa escucha el canal personal del dueño de su tienda y de nadie más', function () {
    canalesEnVivo();
    $e = Pedidos::armar();
    $activa = administradoraDeLaTienda($e);
    $inactiva = administradoraDeLaTienda($e);
    DB::table('business_memberships')->where('user_id', $inactiva->id)->update(['is_active' => false]);
    $otra = Pedidos::armar();
    $ajena = administradoraDeLaTienda($otra);

    $delDueno = 'private-App.Models.User.'.$e->dueno->getKey();
    $casos = [
        [$e->dueno, $delDueno, 200], [$activa, $delDueno, 200], [$inactiva, $delDueno, 403],
        [$ajena, $delDueno, 403], [$e->domi, $delDueno, 403], [$e->vecino, $delDueno, 403],
        // Ella no escucha la cuenta del vecino, del domiciliario ni de otro dueño; el domiciliario tampoco la suya.
        [$activa, 'private-App.Models.User.'.$activa->getKey(), 200],
        [$e->domi, 'private-App.Models.User.'.$activa->getKey(), 403],
        [$activa, 'private-App.Models.User.'.$e->vecino->getKey(), 403],
        [$activa, 'private-App.Models.User.'.$e->domi->getKey(), 403],
        [$activa, 'private-App.Models.User.'.$otra->dueno->getKey(), 403],
    ];

    foreach ($casos as $i => [$quien, $canal, $estado]) {
        Sanctum::actingAs(User::findOrFail($quien->getKey()));
        $r = $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $canal]);
        expect([$i, $canal, $r->status()])->toBe([$i, $canal, $estado]);
    }
});
