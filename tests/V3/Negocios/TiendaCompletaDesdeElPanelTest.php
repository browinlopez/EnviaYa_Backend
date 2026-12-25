<?php

declare(strict_types=1);

use App\Models\Business\BusinessCategoryField;
use App\Services\CatalogoDeProductos;
use App\Services\Inventario\ComprasDeLaTienda;
use App\Services\Inventario\ConteoDeExistencias;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// La central da de alta la tienda completa y ve lo que lleva el tendero: horario, surtido, cuentas.

it('los campos del tipo que se llenan al crear el negocio quedan guardados', function () {
    $campo = BusinessCategoryField::create(['business_category_id' => 1, 'name' => 'Horario de domicilio', 'data_type' => 'text']);
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/businesses', [
        'name' => 'Tienda Con Campos', 'type' => 1, 'extra_fields' => [$campo->id => 'De 8 a 6'],
    ])->assertCreated()->json('busines_id');

    expect(DB::table('business_field_values')->where('business_id', $id)->where('field_id', $campo->id)->value('value'))
        ->toBe('De 8 a 6');
});

it('quien ve negocios sin el permiso de tipos lee el tipo y sus campos, pero no los cambia', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));

    $this->getJson('/v1/admin/categories?scope=business')->assertOk();
    $this->getJson('/v1/admin/business-categories/1/fields')->assertOk();
    $this->postJson('/v1/admin/categories', ['scope' => 'business', 'name' => 'Otro'])->assertForbidden();
    $this->getJson('/v1/admin/categories?scope=product')->assertForbidden();
});

it('la central pone el horario, un día especial y la pausa con las reglas del tendero', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'America/Bogota'));
    [, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs(Personas::con(4));
    $base = "/v1/admin/tiendas/{$negocio->id}";

    $this->getJson("{$base}/horario")->assertOk()->assertJsonPath('configurado', false);
    $this->putJson("{$base}/horario", ['semana' => ['1' => [['abre' => '07:00', 'cierra' => '13:00']]]])->assertOk()
        ->assertJsonPath('configurado', true)->assertJsonPath('semana.1.0.abre', '07:00');
    $this->putJson("{$base}/horario", ['semana' => ['1' => [['abre' => '07:00', 'cierra' => '13:00'], ['abre' => '12:00', 'cierra' => '14:00']]]])
        ->assertUnprocessable();

    $this->putJson("{$base}/horario/excepciones", ['fecha' => '2026-12-08', 'cerrado' => true, 'motivo' => 'Festivo'])->assertOk();
    $this->deleteJson("{$base}/horario/excepciones/2026-12-08")->assertOk();

    $this->putJson("{$base}/recibiendo", ['accepting_orders' => false])->assertOk()
        ->assertJsonPath('interruptor_encendido', false)->assertJsonPath('pausa_hasta', null);
    expect((bool) DB::table('businesses')->where('id', $negocio->id)->value('is_accepting_orders'))->toBeFalse();
    $this->putJson("{$base}/recibiendo", ['accepting_orders' => true])->assertOk()->assertJsonPath('interruptor_encendido', true);

    $this->getJson('/v1/admin/tiendas/999999/horario')->assertNotFound();
});

it('la central agrega, corrige y retira un producto del surtido sin borrar la oferta', function () {
    [, $negocio] = Tiendas::conDueno();
    $producto = Surtido::producto();
    Sanctum::actingAs(Personas::con(4));
    $base = "/v1/admin/tiendas/{$negocio->id}/surtido";

    $buscado = collect($this->getJson("{$base}/catalogo?q=".urlencode($producto->name))->assertOk()->json('data'))
        ->firstWhere('products_id', (int) $producto->id);
    expect($buscado['ya_lo_tienes'])->toBeFalse();

    $this->postJson($base, ['products_id' => $producto->id, 'price' => 2500, 'amount' => 10])->assertCreated()
        ->assertJsonPath('data.price', 2500)->assertJsonPath('data.amount', 10);
    $this->putJson("{$base}/{$producto->id}", ['price' => 3000, 'amount' => 4])->assertOk()
        ->assertJsonPath('data.price', 3000)->assertJsonPath('data.amount', 4);
    expect(collect($this->getJson($base)->assertOk()->json('data'))->pluck('products_id'))->toContain((int) $producto->id);

    $this->postJson("{$base}/{$producto->id}/retirar")->assertOk();
    $fila = DB::table('business_products')->where('business_id', $negocio->id)->where('product_id', $producto->id)->first();
    expect($fila)->not->toBeNull()->and((bool) $fila->is_active)->toBeFalse()
        ->and(collect($this->getJson($base)->json('data'))->pluck('products_id'))->not->toContain((int) $producto->id);
    $this->putJson("{$base}/{$producto->id}", ['price' => 1])->assertNotFound();

    // Lo propio de otra tienda no se ofrece en esta.
    $otra = Tiendas::crear();
    $propio = app(CatalogoDeProductos::class)->proponer(['name' => 'Propio de otra tienda'], 'tendero', (int) $otra->id);
    $this->postJson($base, ['products_id' => $propio->id, 'price' => 100])->assertNotFound();
});

it('compras, proveedores, conteos y entregas al dueño se leen solo con finanzas', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $proveedor = app(ComprasDeLaTienda::class)->guardarProveedor((int) $negocio->id, ['name' => 'Distribuidora Prueba']);
    $conteo = app(ConteoDeExistencias::class)->abrir((int) $negocio->id, (int) $dueno->getKey());
    DB::table('business_cash_handovers')->insert(['business_id' => $negocio->id, 'amount' => 50000, 'registered_by' => $dueno->getKey()]);
    Sanctum::actingAs(Personas::con(4));
    $base = "/v1/admin/tiendas/{$negocio->id}";

    $this->getJson("{$base}/proveedores")->assertOk()->assertJsonPath('proveedores.0.id', $proveedor);
    $this->getJson("{$base}/compras")->assertOk()->assertJsonPath('compras', []);
    $this->getJson("{$base}/compras/999999")->assertNotFound();
    $this->getJson("{$base}/conteos")->assertOk()->assertJsonPath('conteos.0.id', $conteo);
    $this->getJson("{$base}/conteos/{$conteo}")->assertOk()->assertJsonPath('conteo.id', $conteo);
    $this->getJson("{$base}/entregas-al-dueno")->assertOk()->assertJsonPath('data.0.amount', 50000)
        ->assertJsonPath('pendiente', 50000)->assertJsonMissingPath('puede_confirmar');

    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));
    foreach (['proveedores', 'compras', 'conteos', 'entregas-al-dueno', 'existencias', 'movimientos'] as $ruta) {
        expect([$ruta, $this->getJson("{$base}/{$ruta}")->status()])->toBe([$ruta, 403]);
    }
});

it('soporte ve la bitácora de un administrador de la tienda y le quita el acceso sin borrarlo', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $admin = $this->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Soporte', 'email' => 'admin-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('business_staff_log')->insert([
        'business_id' => $negocio->id, 'user_id' => $admin, 'action' => 'caja_cerrada',
        'method' => 'POST', 'path' => '/negocio/caja/cerrar', 'status' => 200,
    ]);
    $base = "/v1/admin/tiendas/{$negocio->id}/equipo";

    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));
    $this->getJson("{$base}/bitacora")->assertOk()->assertJsonPath('data.0.label', 'Cerró la caja');
    $this->postJson("{$base}/{$admin}/desactivar")->assertForbidden();

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("{$base}/{$admin}/desactivar")->assertOk();
    $this->postJson("{$base}/{$admin}/desactivar")->assertNotFound();
    // El dueño no es administrador: no se le quita por aquí.
    $this->postJson("{$base}/{$dueno->getKey()}/desactivar")->assertNotFound();
    expect(DB::table('business_memberships')->where('business_id', $negocio->id)->where('user_id', $admin)->value('is_active'))
        ->toBeFalse()->and(DB::table('users')->where('id', $admin)->exists())->toBeTrue();
});

it('sin gestionar negocios se ven el horario y el surtido, pero no se cambian', function () {
    [, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));
    $base = "/v1/admin/tiendas/{$negocio->id}";

    $this->getJson("{$base}/horario")->assertOk();
    $this->getJson("{$base}/surtido")->assertOk();
    $this->putJson("{$base}/horario", ['semana' => []])->assertForbidden();
    $this->putJson("{$base}/recibiendo", ['accepting_orders' => false])->assertForbidden();
    $this->postJson("{$base}/surtido", ['products_id' => 1, 'price' => 1])->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'impulsadores']));
    $this->getJson("{$base}/horario")->assertForbidden();
});
