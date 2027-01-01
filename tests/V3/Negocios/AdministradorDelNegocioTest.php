<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El administrador opera el día; salarios, ganancia, precios y equipo siguen siendo del dueño.

function administradorDe(User $dueno, array $tiendas): User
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

it('el administrador entra a la operación del día y no a lo sensible', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['address' => 'Carrera 7 # 12-30']);
    $admin = administradorDe($dueno, [$negocio->id]);

    Sanctum::actingAs($admin);
    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('business_role', 'administrador')
        ->assertJsonPath('businesses.0.address', 'Carrera 7 # 12-30')
        ->assertJsonPath('store_user_id', (int) $dueno->getKey())
        ->assertJsonPath('permissions.pedidos.view', true)
        ->assertJsonPath('permissions.dia.view', true)
        ->assertJsonPath('permissions.ingresos.view', false)
        ->assertJsonPath('permissions.promociones.view', false)
        ->assertJsonPath('permissions.equipo.view', false);

    foreach (['pedidos', 'cierre-del-dia', 'horario', 'efectivo', 'torre', 'resumen-por-dia'] as $ruta) {
        $this->getJson("/v1/negocio/{$ruta}")->assertOk();
    }

    foreach (['cuanto-te-queda', 'costos', 'gastos', 'ingresos', 'promociones', 'equipo', 'mas-vendidos', 'inventario/compras'] as $ruta) {
        expect([$ruta, $this->getJson("/v1/negocio/{$ruta}")->status()])->toBe([$ruta, 403]);
    }
    $this->putJson('/v1/negocio/me', ['name' => 'Otra'])->assertForbidden();
    $this->postJson('/v1/negocio/inventario/traslados', [])->assertForbidden();
    $this->getJson('/v1/negocio/cierre-del-dia?fecha='.now()->subDay()->toDateString())->assertForbidden();

    // El resumen del administrador es solo el de hoy, aunque pida el mes.
    $dias = $this->getJson('/v1/negocio/resumen-por-dia?desde='.now()->subDays(20)->toDateString())->assertOk()->json();
    expect(collect($dias['dias'] ?? $dias)->count())->toBeLessThanOrEqual(1);
});

it('al administrador no le llegan costos ni puede cambiar el precio del catálogo', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 3500);
    DB::table('business_products')->where('id', $oferta->id)->update(['unit_cost' => 2000]);
    $admin = administradorDe($dueno, [$negocio->id]);

    Sanctum::actingAs($admin);
    $productos = $this->getJson('/v1/negocio/productos')->assertOk()->json();
    expect(json_encode($productos))->not->toContain('"costo"');

    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['price' => 9900, 'costo' => 1])->assertOk();
    $fila = DB::table('business_products')->where('id', $oferta->id)->first();
    expect((float) $fila->price)->toBe(3500.0)->and((float) $fila->unit_cost)->toBe(2000.0);

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['price' => 9900])->assertOk();
    expect((float) DB::table('business_products')->where('id', $oferta->id)->value('price'))->toBe(9900.0);
});

it('el dueño elige a qué tiendas entra cada administrador y lo puede desactivar', function () {
    [$dueno, $tienda1] = Tiendas::conDueno();
    $tienda2 = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $tienda2->getKey());
    $admin = administradorDe($dueno, [$tienda1->id]);

    Sanctum::actingAs($admin);
    $this->getJson('/v1/negocio/me', ['X-Negocio' => (string) $tienda2->id])->assertForbidden();

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/equipo/{$admin->id}", ['tiendas' => [$tienda1->id, $tienda2->id]])->assertOk();
    $this->getJson('/v1/negocio/equipo')->assertOk()->assertJsonPath('data.0.tiendas', collect([(int) $tienda1->id, (int) $tienda2->id])->sort()->values()->all());

    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/me', ['X-Negocio' => (string) $tienda2->id])->assertOk();

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/equipo/{$admin->id}", ['tiendas' => []])->assertOk();
    expect(DB::table('business_memberships')->where('user_id', $admin->id)->where('is_active', true)->exists())->toBeFalse();

    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/me')->assertForbidden();
});

it('otro dueño no toca a un administrador ajeno ni se asignan tiendas de otro', function () {
    [$dueno] = Tiendas::conDueno();
    [$otro, $ajena] = Tiendas::conDueno();
    $admin = administradorDe($otro, [$ajena->id]);

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/equipo/{$admin->id}", ['tiendas' => []])->assertNotFound();
    $this->postJson("/v1/negocio/equipo/{$admin->id}/clave", ['password' => 'OtraClave123'])->assertNotFound();
    $this->postJson('/v1/negocio/equipo', [
        'name' => 'X', 'email' => 'x-'.uniqid().'@pruebas.vecipaya.com', 'password' => 'ClaveSegura123', 'tiendas' => [$ajena->id],
    ])->assertStatus(422);
});

it('la clave provisional nueva cierra las sesiones del administrador', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradorDe($dueno, [$negocio->id]);
    $admin->createToken('panel');

    Sanctum::actingAs($dueno);
    $this->postJson("/v1/negocio/equipo/{$admin->id}/clave", ['password' => 'NuevaClave123'])->assertOk();

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->count())->toBe(0)
        ->and((bool) DB::table('users')->where('id', $admin->id)->value('must_change_password'))->toBeTrue();
});

it('el administrador entrega el efectivo, el dueño lo confirma y queda en la bitácora', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradorDe($dueno, [$negocio->id]);

    Sanctum::actingAs($admin);
    $id = $this->postJson('/v1/negocio/entregas-al-dueno', ['amount' => 50000, 'note' => 'Lo del turno'])
        ->assertCreated()->json('id');
    $this->postJson("/v1/negocio/entregas-al-dueno/{$id}/resolver", ['accion' => 'confirmar'])->assertForbidden();

    expect(DB::table('notifications')->where('user_id', $dueno->getKey())->where('type', 'entrega_de_efectivo')->exists())
        ->toBeTrue();

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/entregas-al-dueno')->assertOk()
        ->assertJsonPath('pendiente', 50000)->assertJsonPath('data.0.registered_by', 'Admin Prueba');
    $this->postJson('/v1/negocio/entregas-al-dueno', ['amount' => 1000])->assertForbidden();
    $this->postJson("/v1/negocio/entregas-al-dueno/{$id}/resolver", ['accion' => 'rechazar'])->assertStatus(422);
    $this->postJson("/v1/negocio/entregas-al-dueno/{$id}/resolver", ['accion' => 'confirmar'])->assertOk();
    $this->postJson("/v1/negocio/entregas-al-dueno/{$id}/resolver", ['accion' => 'confirmar'])->assertStatus(409);

    // Lo último es el intento de confirmar que el servidor le negó: queda, marcado como no hecho.
    $this->getJson('/v1/negocio/equipo/bitacora')->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('data.0.action', 'entrega_resuelta')->assertJsonPath('data.0.ok', false)
        ->assertJsonPath('data.1.user_name', 'Admin Prueba')
        ->assertJsonPath('data.1.label', 'Registró una entrega de efectivo al dueño')
        ->assertJsonPath('data.1.detail.amount', 50000);
});

it('VeciPa\'Ya apaga un módulo a una tienda y deja de responderle', function () {
    [$dueno, $negocio] = Tiendas::conDueno();

    Sanctum::actingAs(Personas::con(4));
    $this->putJson("/v1/admin/tiendas/{$negocio->id}/modulos", ['modulos' => ['mostrador' => false], 'motivo' => 'Prueba'])
        ->assertOk();
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/modulos")->assertOk()
        ->assertJsonPath('data.0.modulo', 'mostrador')->assertJsonPath('data.0.encendido', false)
        ->assertJsonPath('equipo.0.rol', 'dueno');

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/ventas-mostrador')->assertForbidden()->assertJsonPath('code', 'modulo_apagado');
    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('permissions.mostrador.view', false)->assertJsonPath('disabled_modules', ['mostrador']);

    Sanctum::actingAs(Personas::con(4));
    $this->putJson("/v1/admin/tiendas/{$negocio->id}/modulos", ['modulos' => ['mostrador' => true]])->assertOk();

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/ventas-mostrador')->assertOk();
});

it('el administrador ve las conversaciones de la tienda y responde como ella', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradorDe($dueno, [$negocio->id]);
    $comprador = Personas::con(1);

    Sanctum::actingAs($comprador);
    $this->postJson('/v1/chats/send-message', [
        'user_id' => $comprador->id, 'recipient_id' => $dueno->id, 'content' => '¿Tienen pan?', 'busines_id' => $negocio->id,
    ])->assertSuccessful();

    Sanctum::actingAs($admin);
    $cabecera = ['X-Negocio' => (string) $negocio->id];
    $chats = $this->postJson('/v1/chats/user-chats', ['user_id' => $admin->id], $cabecera)->assertOk()->json();
    expect(json_encode($chats, JSON_UNESCAPED_UNICODE))->toContain('¿Tienen pan?');

    $this->postJson('/v1/chats/send-message', [
        'user_id' => $admin->id, 'recipient_id' => $comprador->id, 'content' => 'Sí, recién salido',
    ], $cabecera)->assertSuccessful();

    // Para el comprador le respondió la tienda; el dueño sabe por la bitácora que fue el administrador.
    expect((int) DB::table('messages')->where('content', 'Sí, recién salido')->value('user_id'))->toBe((int) $dueno->id);
    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/equipo/bitacora')->assertOk()
        ->assertJsonPath('data.0.action', 'mensaje')->assertJsonPath('data.0.user_name', 'Admin Prueba');

    // Sin la cabecera de una tienda suya, el administrador no lee chats ajenos.
    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->postJson('/v1/chats/user-chats', ['user_id' => $dueno->id])->assertForbidden();
});

it('el administrador con la clave que le dio el dueño no opera hasta poner la suya', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradorDe($dueno, [$negocio->id]);
    Sanctum::actingAs($dueno);
    $this->postJson("/v1/negocio/equipo/{$admin->id}/clave", ['password' => 'Provisional123'])->assertOk();

    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/me')->assertOk();
    $this->getJson('/v1/negocio/pedidos')->assertForbidden()->assertJsonPath('reason', 'must_change_password');
    $this->postJson('/v1/chats/user-chats', ['user_id' => $admin->id], ['X-Negocio' => (string) $negocio->id])
        ->assertForbidden()->assertJsonPath('reason', 'must_change_password');

    DB::table('users')->where('id', $admin->id)->update(['must_change_password' => false]);
    Sanctum::actingAs(User::findOrFail($admin->id));
    $this->getJson('/v1/negocio/pedidos')->assertOk();
});

it('la marca de clave provisional no bloquea al dueño de la tienda', function () {
    [$dueno] = Tiendas::conDueno();
    DB::table('users')->where('id', $dueno->getKey())->update(['must_change_password' => true]);

    Sanctum::actingAs(User::findOrFail($dueno->getKey()));
    $this->getJson('/v1/negocio/pedidos')->assertOk();
});

it('el administrador desactivado que entra sabe de qué tienda salió', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['name' => 'Tienda Doña Marta']);
    $admin = administradorDe($dueno, [$negocio->id]);

    $this->postJson('/v1/login', ['email' => $admin->email, 'password' => 'ClaveSegura123'])
        ->assertOk()->assertJsonMissingPath('tienda_que_dejo');

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/equipo/{$admin->id}", ['tiendas' => []])->assertOk();

    $this->postJson('/v1/login', ['email' => $admin->email, 'password' => 'ClaveSegura123'])
        ->assertOk()->assertJsonPath('user.rol', null)->assertJsonPath('tienda_que_dejo', 'Tienda Doña Marta');
});
