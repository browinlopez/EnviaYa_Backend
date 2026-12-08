<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function comoArea(string $area, string $nivel = Area::NIVEL_GESTOR): User
{
    $yo = Personas::con(4, ['area' => $area, 'nivel' => $nivel]);
    Sanctum::actingAs($yo);

    return $yo;
}

it('las siete áreas quedan instaladas', function () {
    expect(Area::pluck('code')->sort()->values()->all())
        ->toContain('sistema', 'gerencia', 'contabilidad', 'marketing', 'comercial', 'sst', 'calidad');
});

it('Marketing gestiona su pauta, ve el catálogo sin editarlo y no toca los pagos', function () {
    comoArea('marketing');

    $this->getJson('/v1/admin/marketing/banners')->assertOk();
    $this->getJson('/v1/admin/marketing/coupons')->assertOk();
    $this->getJson('/v1/admin/businesses')->assertOk();
    $this->getJson('/v1/admin/payments')->assertForbidden();
    $this->postJson('/v1/admin/businesses', ['name' => 'Intento'])->assertForbidden()
        ->assertJsonPath('message', 'Tu área (Marketing) puede consultar esta sección, pero no modificarla.');
});

it('Contabilidad gestiona pagos y efectivo, y solo consulta los pedidos', function () {
    comoArea('contabilidad');

    $this->getJson('/v1/admin/payments')->assertOk();
    $this->getJson('/v1/admin/cash-deposits')->assertOk();
    $this->getJson('/v1/admin/orders')->assertOk();
    $this->postJson('/v1/admin/products', ['name' => 'X'])->assertForbidden();
});

it('SST llega a los domiciliarios y a nada de dinero ni pauta', function () {
    comoArea('sst');

    $this->getJson('/v1/admin/domiciliaries')->assertOk();
    $this->getJson('/v1/admin/payments')->assertForbidden();
    $this->getJson('/v1/admin/businesses')->assertForbidden();
    $this->getJson('/v1/admin/marketing/banners')->assertForbidden();
});

it('Calidad mira reseñas y negocios pero no edita negocios', function () {
    comoArea('calidad');

    $this->getJson('/v1/admin/reviews')->assertOk();
    $this->getJson('/v1/admin/businesses')->assertOk();
    $this->postJson('/v1/admin/businesses', ['name' => 'X'])->assertForbidden();
});

it('Comercial mantiene el catálogo pero no reparte permisos', function () {
    comoArea('comercial');

    $this->getJson('/v1/admin/businesses')->assertOk();
    $this->getJson('/v1/admin/products')->assertOk();
    $this->getJson('/v1/admin/areas')->assertForbidden();
});

it('Gerencia lo ve todo y no cambia nada', function () {
    comoArea('gerencia');

    $this->getJson('/v1/admin/payments')->assertOk();
    $this->getJson('/v1/admin/orders')->assertOk();
    $this->getJson('/v1/admin/marketing/banners')->assertOk();
    $this->postJson('/v1/admin/businesses', ['name' => 'X'])->assertForbidden();
    $this->postJson('/v1/admin/marketing/coupons', ['code' => 'X'])->assertForbidden();
    $this->getJson('/v1/admin/areas')->assertForbidden();
});

it('el nivel consulta del área ve lo mismo que el gestor y no modifica nada', function () {
    comoArea('marketing', Area::NIVEL_CONSULTA);

    $this->getJson('/v1/admin/marketing/coupons')->assertOk();
    $this->postJson('/v1/admin/marketing/coupons', [
        'code' => 'NOPUEDO', 'type' => 'percent', 'value' => 10,
        'starts_at' => now()->toDateString(), 'ends_at' => now()->addDay()->toDateString(),
    ])->assertForbidden();
    expect(DB::table('coupons')->where('code', 'NOPUEDO')->exists())->toBeFalse();
});

it('solo Tecnología entra al gestor de áreas, y el área de sistema no se toca ni se borra', function () {
    comoArea('sistema');
    $sistema = Area::where('code', 'sistema')->firstOrFail();

    $this->getJson('/v1/admin/areas')->assertOk();
    $this->putJson("/v1/admin/areas/{$sistema->id}", ['name' => 'Otro'])->assertStatus(422);
    $this->deleteJson("/v1/admin/areas/{$sistema->id}")->assertStatus(422);

    comoArea('gerencia');
    $this->getJson('/v1/admin/areas')->assertForbidden();
});

it('no se elimina un área que tiene personas', function () {
    Personas::con(4, ['area' => 'marketing']);
    comoArea('sistema');

    $this->deleteJson('/v1/admin/areas/'.Area::where('code', 'marketing')->value('id'))->assertStatus(422);
});

it('no se le quita el gestor de áreas a la propia área', function () {
    $yo = comoArea('sistema');
    $id = $this->postJson('/v1/admin/areas', [
        'name' => 'Tecnología B', 'permissions' => ['areas' => ['view' => true, 'manage' => true]],
    ])->assertCreated()->json('id');
    DB::table('users')->where('id', $yo->getKey())->update(['area_id' => $id]);
    Sanctum::actingAs(User::find($yo->getKey()));

    $this->putJson("/v1/admin/areas/{$id}", ['permissions' => ['panel' => ['view' => true]]])->assertStatus(422);
    expect(Area::find($id)->puedeGestionar('areas'))->toBeTrue();
});

it('gestionar implica ver al guardar la matriz', function () {
    comoArea('sistema');

    $id = $this->postJson('/v1/admin/areas', [
        'name' => 'Prueba V3', 'permissions' => ['pagos' => ['view' => false, 'manage' => true]],
    ])->assertCreated()->json('id');

    expect(Area::find($id)->puedeVer('pagos'))->toBeTrue()->and(Area::find($id)->puedeGestionar('pagos'))->toBeTrue();
});

it('mis permisos devuelve el área y el catálogo completo para dibujar el menú', function () {
    comoArea('sst');

    $r = $this->getJson('/v1/admin/me/permissions')->assertOk();

    expect($r->json('area.code'))->toBe('sst')
        ->and($r->json('permissions'))->toHaveKey('domiciliarios')->not->toHaveKey('pagos')
        ->and(count($r->json('catalog')))->toBeGreaterThan(count($r->json('permissions')));
});

it('consulta en SST lee documentos e incidentes pero no los registra', function () {
    comoArea('sst', Area::NIVEL_CONSULTA);

    $this->getJson('/v1/admin/sst/documentos')->assertOk();
    $this->getJson('/v1/admin/sst/incidentes')->assertOk();
    $this->postJson('/v1/admin/sst/documentos', ['domiciliary_id' => 1, 'type' => 'soat'])->assertForbidden();
    $this->postJson('/v1/admin/sst/incidentes', ['occurred_at' => now()->toDateTimeString(), 'type' => 'caida', 'description' => 'x'])
        ->assertForbidden();
});

it('un auxiliar de Tecnología tampoco reparte permisos', function () {
    comoArea('sistema', Area::NIVEL_CONSULTA);

    $this->getJson('/v1/admin/areas')->assertForbidden();
});

it('Tecnología cambia el nivel de otro, pero nadie se pone a sí mismo en consulta', function () {
    $otro = Personas::con(4, ['area' => 'marketing', 'nivel' => Area::NIVEL_CONSULTA]);
    $yo = comoArea('sistema');

    $this->putJson("/v1/admin/areas-members/{$otro->getKey()}", ['access_level' => Area::NIVEL_GESTOR])->assertOk();
    $r = $this->putJson("/v1/admin/areas-members/{$yo->getKey()}", ['access_level' => Area::NIVEL_CONSULTA])->assertStatus(422);

    expect($r->json('message'))->toContain('a ti mismo');
    Sanctum::actingAs($otro->fresh());
    $this->getJson('/v1/admin/me/permissions')->assertOk()->assertJsonPath('access_level', 'gestor');
});

it('mis permisos declara el nivel y llega ya recortado', function () {
    comoArea('marketing', Area::NIVEL_CONSULTA);

    $r = $this->getJson('/v1/admin/me/permissions')->assertOk();
    $permisos = $r->json('permissions');

    expect($r->json('access_level'))->toBe('consulta')
        ->and($permisos['marketing.banners']['view'])->toBeTrue()
        ->and($permisos['marketing.banners']['manage'])->toBeFalse();
});
