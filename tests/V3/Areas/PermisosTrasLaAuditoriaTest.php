<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Chat\ChatParticipant;
use App\Models\Operacion\LandingRequest;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Lo que la auditoría de permisos confirmó y el dueño decidió, área por área.

function enArea(string $area): User
{
    $yo = Personas::con(4, ['area' => $area]);
    Sanctum::actingAs($yo);

    return $yo;
}

function permisoDe(string $area, string $modulo): ?object
{
    return DB::table('area_modules as m')->join('areas as a', 'a.id', '=', 'm.area_id')
        ->where('a.code', $area)->where('m.module', $modulo)->first(['m.can_view', 'm.can_manage']);
}

function migracionDeLaAuditoria(): object
{
    return require database_path('migrations_v3/2026_12_30_100000_area_de_operaciones_y_permisos_de_la_auditoria.php');
}

it('Operaciones reasigna el domiciliario y cancela un pedido, sin tocar pagos', function () {
    $e = Pedidos::armar();
    $enCamino = Flota::despachado($e);
    $aceptado = Flota::aceptado($e); // lo arma la tienda: va antes de entrar como el área
    $otro = Flota::domiId(Flota::otroDomi($e->negocio));

    enArea('operaciones');
    $this->postJson("/v1/admin/orders/{$enCamino}/asignar-domiciliario", ['domiciliary_id' => $otro])
        ->assertOk()->assertJsonPath('order.state', 3);

    $this->postJson("/v1/admin/orders/{$aceptado}/mover-estado", ['state' => 5, 'motivo' => 'La tienda cerró'])
        ->assertOk()->assertJsonPath('order.state', 5);

    $this->getJson('/v1/admin/orders/torre-de-control')->assertOk();
    $this->getJson('/v1/admin/domiciliaries')->assertOk();
    $this->getJson('/v1/admin/fallos')->assertOk();
    $this->getJson('/v1/admin/payments')->assertOk();
    $this->getJson('/v1/admin/orders-opciones')->assertOk()
        ->assertJsonStructure(['negocios' => [['id', 'name', 'municipality_id', 'municipality_name']]]);
    $this->postJson('/v1/admin/payments/cuadres/correr')->assertForbidden();
    $this->postJson('/v1/admin/businesses', ['name' => 'X'])->assertForbidden();
});

it('Calidad responde un chat como soporte y ve los fallos', function () {
    $e = Pedidos::armar();
    $chat = (int) DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $e->negocio->id]);
    foreach ([$e->vecino, $e->dueno] as $quien) {
        ChatParticipant::create(['chat_id' => $chat, 'user_id' => $quien->user_id, 'role_id' => $quien->rol, 'joined_at' => now()]);
    }

    enArea('calidad');
    $this->postJson("/v1/admin/chats/{$chat}/soporte", ['content' => 'Ya revisamos tu pedido.'])->assertCreated();
    $this->getJson('/v1/admin/fallos')->assertOk();
    $this->postJson('/v1/admin/fallos/marcar', [])->assertForbidden();
});

it('los documentos del domiciliario los abren SST y Tecnología, nadie más', function () {
    $domi = Flota::domiId(Personas::con(3));

    foreach (['contabilidad', 'calidad', 'gerencia', 'operaciones'] as $area) {
        enArea($area);
        $this->getJson("/v1/admin/domiciliaries/{$domi}")->assertOk();
        $this->getJson("/v1/admin/domiciliaries/{$domi}/documentos")->assertForbidden();
    }

    foreach (['sst', 'sistema'] as $area) {
        enArea($area);
        $this->getJson("/v1/admin/domiciliaries/{$domi}/documentos")->assertOk()->assertJsonStructure(['catalogo', 'documentos']);
    }
});

it('el Panel de inicio no manda clientes, flota ni ganancias a quien no tiene esos módulos', function () {
    Flota::aceptado(Pedidos::armar());

    enArea('comercial');
    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();
    expect($r->json('couriers'))->toBe([])
        ->and($r->json('totals'))->not->toHaveKey('courier_earnings')
        ->and($r->json('recent_orders.0'))->not->toHaveKeys(['buyer_name', 'buyer_phone', 'address', 'domiciliary_name', 'domiciliary_fee']);

    // SST ve la flota (es su trabajo) pero no lo que gana ni quién compra.
    enArea('sst');
    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();
    expect($r->json('couriers'))->not->toBeEmpty()
        ->and($r->json('couriers.0'))->toHaveKey('name')->not->toHaveKey('earnings')
        ->and($r->json('recent_orders.0'))->not->toHaveKey('buyer_name')->toHaveKey('domiciliary_name');

    enArea('sistema');
    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();
    expect($r->json('totals'))->toHaveKey('courier_earnings')
        ->and($r->json('couriers.0'))->toHaveKey('earnings')
        ->and($r->json('recent_orders.0'))->toHaveKeys(['buyer_name', 'buyer_phone', 'address']);
});

it('las finanzas del tendero piden su propia llave, no basta con ver negocios', function () {
    $id = (int) Pedidos::armar()->negocio->id;

    foreach (['comercial', 'calidad', 'operaciones', 'marketing', 'asesores_comerciales'] as $area) {
        enArea($area);
        $this->getJson("/v1/admin/businesses/{$id}")->assertOk();
        $this->getJson("/v1/admin/businesses/{$id}/finanzas")->assertForbidden();
        $this->getJson('/v1/admin/tiendas/cajas')->assertForbidden();
        $this->getJson("/v1/admin/tiendas/{$id}/existencias")->assertForbidden();
    }

    foreach (['contabilidad', 'gerencia', 'sistema'] as $area) {
        enArea($area);
        $this->getJson("/v1/admin/businesses/{$id}/finanzas")->assertOk();
        $this->getJson('/v1/admin/tiendas/cajas')->assertOk();
    }
});

it('Gerencia ve Efectivo y todo lo de Comercial, sin operarlo', function () {
    enArea('gerencia');

    $this->getJson('/v1/admin/cash-deposits')->assertOk();
    $this->getJson('/v1/admin/cash-balances')->assertOk();
    $this->getJson('/v1/admin/comercial/resumen')->assertOk();
    $this->getJson('/v1/admin/comercial/prospectos')->assertOk();
    $this->getJson('/v1/admin/impulsadores')->assertOk();
    $this->getJson('/v1/admin/marketing/referidos')->assertOk();
    $this->getJson('/v1/admin/comercial/pagos')->assertOk();
    $this->postJson('/v1/admin/cash-deposits', [])->assertForbidden();
    $this->postJson('/v1/admin/comercial/prospectos', [])->assertForbidden();
    $this->getJson('/v1/admin/sst/documentos')->assertForbidden();
});

it('Contabilidad consulta los métodos de pago y la tarifa de Bold, sin cambiarlos', function () {
    enArea('contabilidad');

    $this->getJson('/v1/admin/payment-methods')->assertOk()->assertJsonStructure(['methods', 'forms']);
    $tarifa = $this->getJson('/v1/admin/settings/pasarela')->assertOk();
    expect(collect($tarifa->json('settings'))->pluck('key')->all())->toContain('pasarela.bold_tarjeta_porcentaje')
        ->and(collect($tarifa->json('settings'))->pluck('key')->filter(fn ($k) => ! str_starts_with($k, 'pasarela.')))->toBeEmpty();
    $this->getJson('/v1/admin/settings')->assertForbidden();
    $this->getJson('/v1/admin/payment-test-accounts')->assertForbidden();
    $this->putJson('/v1/admin/payment-methods/1', ['estado' => 'apagado'])->assertForbidden();

    enArea('operaciones');
    $this->getJson('/v1/admin/payment-methods')->assertForbidden();
});

it('las solicitudes de la web se reparten por tipo entre las áreas', function () {
    foreach (['eliminacion', 'domiciliario', 'comercio', 'conjunto', 'pqrs'] as $tipo) {
        LandingRequest::create([
            'code' => LandingRequest::siguienteRadicado(), 'type' => $tipo, 'contact' => "{$tipo}@correo.test",
            'state' => LandingRequest::NUEVA,
        ]);
    }
    $id = fn (string $tipo) => LandingRequest::where('contact', "{$tipo}@correo.test")->value('id');
    $tipos = fn () => collect($this->getJson('/v1/admin/solicitudes')->assertOk()->json('data'))
        ->pluck('type')->unique()->sort()->values()->all();

    enArea('calidad');
    expect($tipos())->toBe(['eliminacion', 'pqrs']);
    $this->getJson("/v1/admin/solicitudes/{$id('comercio')}")->assertForbidden();
    $this->putJson("/v1/admin/solicitudes/{$id('comercio')}", ['state' => 1])->assertForbidden();
    $this->putJson("/v1/admin/solicitudes/{$id('eliminacion')}", ['state' => 1])->assertOk();

    enArea('sst');
    expect($tipos())->toBe(['domiciliario']);
    $this->putJson("/v1/admin/solicitudes/{$id('domiciliario')}", ['state' => 1])->assertOk();
    expect($this->getJson('/v1/admin/solicitudes')->json('tipos'))->toBe(['domiciliario']);

    enArea('asesores_comerciales');
    expect($tipos())->toBe(['comercio', 'conjunto']);
    $this->getJson("/v1/admin/solicitudes/{$id('eliminacion')}")->assertForbidden();

    enArea('sistema');
    expect($tipos())->toContain('eliminacion', 'domiciliario', 'comercio', 'conjunto', 'pqrs');
});

it('el canal en vivo de la torre exige el módulo de órdenes, no solo ser del equipo', function () {
    $canal = Broadcast::driver()->getChannels()['admin.torre'];

    expect($canal(Personas::con(4, ['area' => 'operaciones'])))->toBeTrue()
        ->and($canal(Personas::con(4, ['area' => 'sst'])))->toBeTrue()
        ->and($canal(Personas::con(4, ['area' => 'marketing'])))->toBeFalse()
        ->and($canal(Personas::con(4, ['area' => 'impulsadores'])))->toBeFalse()
        ->and($canal(Personas::con(1)))->toBeFalse();
});

it('la migración suma y quita lo puntual y respeta lo que Tecnología ajustó a mano', function () {
    // El estado de antes: sin Operaciones y con los permisos que la auditoría encontró.
    DB::table('areas')->where('code', 'operaciones')->update(['code' => 'operaciones_vieja']);
    $calidad = Area::where('code', 'calidad')->value('id');
    $gerencia = Area::where('code', 'gerencia')->value('id');
    DB::table('area_modules')->where('area_id', $calidad)->where('module', 'chats')->update(['can_manage' => false]);
    DB::table('area_modules')->where('area_id', $calidad)->where('module', 'fallos')->update(['can_view' => false]);
    DB::table('area_modules')->upsert(
        [['area_id' => $gerencia, 'module' => 'sst.documentos', 'can_view' => true, 'can_manage' => false]],
        ['area_id', 'module'], ['can_view', 'can_manage'],
    );
    DB::table('area_modules')->where('area_id', $gerencia)->where('module', 'efectivo')->update(['can_view' => false]);
    // Lo que Tecnología puso a mano: Calidad con usuarios y Contabilidad gestionando finanzas.
    DB::table('area_modules')->upsert(
        [['area_id' => $calidad, 'module' => 'usuarios', 'can_view' => true, 'can_manage' => true]],
        ['area_id', 'module'], ['can_view', 'can_manage'],
    );
    $contabilidad = Area::where('code', 'contabilidad')->value('id');
    DB::table('area_modules')->where('area_id', $contabilidad)->where('module', 'negocios.finanzas')
        ->update(['can_manage' => true]);
    $filas = DB::table('area_modules')->count();

    migracionDeLaAuditoria()->up();
    migracionDeLaAuditoria()->up(); // repetirla no cambia nada

    expect(Area::where('code', 'operaciones')->firstOrFail()->puedeGestionar('ordenes'))->toBeTrue()
        ->and(permisoDe('calidad', 'chats'))->toEqual((object) ['can_view' => true, 'can_manage' => true])
        ->and(permisoDe('calidad', 'fallos')->can_view)->toBeTrue()
        ->and(permisoDe('gerencia', 'efectivo')->can_view)->toBeTrue()
        ->and(permisoDe('sst', 'solicitudes'))->toEqual((object) ['can_view' => true, 'can_manage' => true])
        // Quitar apaga la fila en vez de borrarla.
        ->and(permisoDe('gerencia', 'sst.documentos'))->toEqual((object) ['can_view' => false, 'can_manage' => false])
        ->and(Area::where('code', 'gerencia')->first()->puedeVer('sst.documentos'))->toBeFalse()
        // Lo ajustado a mano sigue igual: ni se borra ni se baja de gestionar a ver.
        ->and(permisoDe('calidad', 'usuarios'))->toEqual((object) ['can_view' => true, 'can_manage' => true])
        ->and(permisoDe('contabilidad', 'negocios.finanzas')->can_manage)->toBeTrue()
        // Operaciones nace con lo que hoy dice la semilla, que ya incluye usuarios y su bloqueo.
        ->and(DB::table('area_modules')->count())->toBe($filas + 10);

    // Bajarla desactiva Operaciones sin borrarla.
    migracionDeLaAuditoria()->down();
    expect((int) DB::table('areas')->where('code', 'operaciones')->value('status'))->toBe(0)
        ->and(permisoDe('gerencia', 'sst.documentos')->can_view)->toBeTrue();
});
