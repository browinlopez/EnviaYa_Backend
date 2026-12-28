<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Negocios\DuenosDelNegocio;
use App\Services\Negocios\PermisosDelAdministrador;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;

// Cada administrador ve solo las opciones del menú que el dueño le da; el dueño siempre todo.

function adminConPermisos(User $dueno, array $tiendas): User
{
    Sanctum::actingAs(User::findOrFail($dueno->id));
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Permisos', 'email' => 'permisos-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => $tiendas,
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);

    return User::findOrFail($id);
}

it('un administrador con solo el Mostrador vende, pero no entra a pedidos, productos ni lo demás', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = adminConPermisos($dueno, [$negocio->id]);

    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['mostrador']])->assertOk()
        ->assertJsonPath('permisos', ['mostrador']);

    Sanctum::actingAs(User::findOrFail($admin->id));
    $me = $this->getJson('/v1/negocio/me')->assertOk();
    expect($me->json('permisos'))->toBe(['mostrador'])
        ->and($me->json('permissions.mostrador.view'))->toBeTrue()
        ->and($me->json('permissions.pedidos.view'))->toBeFalse()
        ->and($me->json('permissions.productos.view'))->toBeFalse()
        ->and($me->json('permissions.inventario.view'))->toBeFalse()
        ->and($me->json('permissions.torre.view'))->toBeFalse()
        ->and($me->json('permissions.dia.view'))->toBeFalse();

    foreach (['caja', 'ventas-mostrador', 'ventas-mostrador/formas-de-pago', 'productos', 'horario'] as $ruta) {
        expect([$ruta, $this->getJson("/v1/negocio/{$ruta}")->status()])->toBe([$ruta, 200]);
    }

    $negadas = ['pedidos', 'pedidos/historial', 'preordenes/pendientes', 'catalogo', 'inventario/existencias',
        'domiciliarios', 'torre', 'efectivo', 'respuestas-rapidas', 'cierre-del-dia', 'resumen-por-dia',
        'entregas-al-dueno', 'creditos', 'clientes/buscar?q=ana'];
    foreach ($negadas as $ruta) {
        $r = $this->getJson("/v1/negocio/{$ruta}");
        expect([$ruta, $r->status(), $r->json('code')])->toBe([$ruta, 403, 'sin_permiso']);
    }
    $this->putJson('/v1/negocio/productos/1', ['price' => 1])->assertForbidden()->assertJsonPath('permiso', 'productos');
    $this->postJson('/v1/chats/user-chats', ['user_id' => $admin->id], ['X-Negocio' => (string) $negocio->id])
        ->assertForbidden()->assertJsonPath('permiso', 'chats');
});

it('los administradores que ya existían conservan todo y el dueño nunca pierde nada', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = adminConPermisos($dueno, [$negocio->id]);
    expect(DB::table('business_memberships')->where('user_id', $admin->id)->value('permissions'))->toBeNull();

    Sanctum::actingAs(User::findOrFail($admin->id));
    expect($this->getJson('/v1/negocio/me')->assertOk()->json('permisos'))->toBe(PermisosDelAdministrador::CLAVES);
    foreach (['pedidos', 'caja', 'productos', 'domiciliarios', 'torre', 'efectivo', 'cierre-del-dia', 'creditos'] as $ruta) {
        expect([$ruta, $this->getJson("/v1/negocio/{$ruta}")->status()])->toBe([$ruta, 200]);
    }

    // Aunque el dueño le quite todo al administrador, a él no se le cierra nada.
    Sanctum::actingAs(User::findOrFail($dueno->id));
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => []])->assertOk();
    expect($this->getJson('/v1/negocio/me')->json('permisos'))->toBe(PermisosDelAdministrador::CLAVES);
    foreach (['pedidos', 'caja', 'productos', 'domiciliarios', 'cierre-del-dia', 'creditos'] as $ruta) {
        expect([$ruta, $this->getJson("/v1/negocio/{$ruta}")->status()])->toBe([$ruta, 200]);
    }
});

it('el dueño cambia los permisos, se ven en el equipo con la última vez y quedan en la bitácora', function () {
    Carbon::setTestNow('2026-12-27 10:00:00');
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = adminConPermisos($dueno, [$negocio->id]);

    Sanctum::actingAs(User::findOrFail($dueno->id));
    $this->getJson('/v1/negocio/equipo')->assertOk()
        ->assertJsonPath('data.0.permisos', PermisosDelAdministrador::CLAVES)
        ->assertJsonPath('data.0.ultima_vez', null);

    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['pedidos', 'chats', 'pedidos']])
        ->assertUnprocessable()->assertJsonValidationErrors('permisos.0');
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['bodega']])
        ->assertUnprocessable()->assertJsonValidationErrors('permisos.0');
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['chats', 'pedidos']])->assertOk()
        ->assertJsonPath('permisos', ['pedidos', 'chats']);

    $this->getJson('/v1/negocio/equipo/bitacora')->assertOk()
        ->assertJsonPath('data.0.action', 'permisos_administrador')
        ->assertJsonPath('data.0.label', 'Cambió lo que puede ver un administrador')
        ->assertJsonPath('data.0.user_id', (int) $dueno->id)
        ->assertJsonPath('data.0.detail.administrador', (int) $admin->id)
        ->assertJsonPath('data.0.detail.permisos', ['pedidos', 'chats']);

    // Entra el administrador: queda la hora, y otra petición al minuto no vuelve a escribir.
    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/pedidos')->assertOk();
    Carbon::setTestNow('2026-12-27 10:01:00');
    $this->getJson('/v1/negocio/pedidos')->assertOk();
    $visto = DB::table('business_memberships')->where('user_id', $admin->id)->value('last_seen_at');
    expect(Carbon::parse($visto)->equalTo(Carbon::parse('2026-12-27 10:00:00')))->toBeTrue();

    Sanctum::actingAs(User::findOrFail($dueno->id));
    $equipo = $this->getJson('/v1/negocio/equipo')->assertOk();
    expect($equipo->json('data.0.permisos'))->toBe(['pedidos', 'chats'])
        ->and($equipo->json('data.0.permisos_por_tienda.'.$negocio->id))->toBe(['pedidos', 'chats'])
        ->and(Carbon::parse($equipo->json('data.0.ultima_vez'))->equalTo(Carbon::parse('2026-12-27 10:00:00')))->toBeTrue();
});

it('el administrador no cambia permisos y otro dueño no toca a uno ajeno', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = adminConPermisos($dueno, [$negocio->id]);
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => PermisosDelAdministrador::CLAVES])
        ->assertForbidden()->assertJsonPath('code', 'solo_dueno');

    Sanctum::actingAs($otroDueno);
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => []])->assertNotFound();
    expect(DB::table('business_memberships')->where('user_id', $admin->id)->value('permissions'))->toBeNull();
});

it('los permisos son por tienda: en la otra tienda del dueño conserva los suyos', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $segunda = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $segunda->getKey());
    $admin = adminConPermisos($dueno, [$negocio->id, $segunda->id]);

    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['mostrador']], ['X-Negocio' => (string) $negocio->id])
        ->assertOk();

    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/pedidos', ['X-Negocio' => (string) $negocio->id])->assertForbidden();
    $this->getJson('/v1/negocio/pedidos', ['X-Negocio' => (string) $segunda->id])->assertOk();
});
