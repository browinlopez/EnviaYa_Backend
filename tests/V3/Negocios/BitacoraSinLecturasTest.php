<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Negocios\BitacoraDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

it('leer el chat o cotizar no es un cambio, pero si se lo negaron sí se anota', function () {
    expect(BitacoraDelNegocio::esLectura('/v1/chats/messages', 200))->toBeTrue()
        ->and(BitacoraDelNegocio::esLectura('/v1/chats/user-chats', 200))->toBeTrue()
        ->and(BitacoraDelNegocio::esLectura('/v1/negocio/ventas-mostrador/cotizar', 200))->toBeTrue()
        ->and(BitacoraDelNegocio::esLectura('/v1/chats/user-chats', 403))->toBeFalse()
        ->and(BitacoraDelNegocio::esLectura('/v1/chats/send-message', 200))->toBeFalse();
});

it('un intento negado sin acción conocida se nombra «sin permiso»; uno conocido conserva su nombre', function () {
    expect(BitacoraDelNegocio::accion('POST', '/v1/chats/user-chats', 403))->toBe('sin_permiso')
        ->and(BitacoraDelNegocio::accion('POST', '/v1/negocio/ventas-mostrador/{id}/cancelar', 403))->toBe('venta_anulada')
        ->and(BitacoraDelNegocio::accion('POST', '/v1/algo-nuevo', 200))->toBe('otra')
        ->and(BitacoraDelNegocio::ETIQUETAS['sin_permiso'])->toBe('Intentó entrar a algo sin permiso');
});

it('la bitácora no muestra las lecturas que quedaron anotadas antes y nombra los intentos negados', function () {
    $e = Pedidos::armar();
    $fila = fn (string $path, int $status, string $accion = 'otra') => [
        'business_id' => $e->negocio->id, 'user_id' => $e->dueno->id, 'action' => $accion,
        'method' => 'POST', 'path' => $path, 'status' => $status, 'detail' => null,
    ];
    DB::table('business_staff_log')->insert([
        $fila('/v1/chats/messages', 200),
        $fila('/v1/chats/user-chats', 200),
        $fila('/v1/chats/user-chats', 403),
        $fila('/v1/negocio/ventas-mostrador', 201, 'venta_mostrador'),
    ]);

    $r = BitacoraDelNegocio::de($e->negocio->id, null, 1, 50);

    expect($r['total'])->toBe(2)
        ->and(collect($r['data'])->pluck('action')->sort()->values()->all())->toBe(['sin_permiso', 'venta_mostrador'])
        ->and(collect($r['data'])->firstWhere('action', 'sin_permiso')['label'])->toBe('Intentó entrar a algo sin permiso');
});

it('una administradora que solo mira el chat no deja renglones en la bitácora', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $id = $this->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Lectora', 'email' => 'lectora-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    $this->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => ['pedidos', 'chats']])->assertOk();
    $antes = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->count();

    Sanctum::actingAs(User::findOrFail($id));
    $this->withHeader('X-Negocio', (string) $e->negocio->id)
        ->postJson('/v1/chats/user-chats', ['user_id' => $e->dueno->id]);

    expect(DB::table('business_staff_log')->where('business_id', $e->negocio->id)->count())->toBe($antes);
});

it('lo que la app carga mientras la administradora tiene la clave provisional no es un intento', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $id = $this->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Nueva', 'email' => 'nueva-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    $antes = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->count();

    Sanctum::actingAs(User::findOrFail($id));
    $this->withHeader('X-Negocio', (string) $e->negocio->id)
        ->postJson('/v1/chats/user-chats', ['user_id' => $id])
        ->assertForbidden()->assertJsonPath('reason', 'must_change_password');

    expect(DB::table('business_staff_log')->where('business_id', $e->negocio->id)->count())->toBe($antes);
});
