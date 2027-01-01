<?php

declare(strict_types=1);

// El selector de tiendas trae pocas columnas con tope, y la ficha trae las cifras del listado.

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('busca por nombre, NIT o dirección y devuelve solo lo del selector', function () {
    $marca = 'Opc'.random_int(100000, 999999);
    $porNombre = Tiendas::crear(['name' => "La Esquina {$marca}"]);
    $porDireccion = Tiendas::crear(['name' => 'Otra tienda', 'address' => "Calle {$marca}"]);
    DB::table('businesses')->where('id', $porDireccion->id)->update(['is_active' => false]);
    Sanctum::actingAs(Personas::con(4));

    $filas = $this->getJson("/v1/admin/businesses/opciones?buscar={$marca}")->assertOk()->json();

    expect(collect($filas)->pluck('busines_id')->sort()->values()->all())
        ->toBe(collect([$porNombre->id, $porDireccion->id])->sort()->values()->all())
        ->and(array_keys($filas[0]))->toBe(['busines_id', 'name', 'NIT', 'address', 'type_name', 'logo', 'state'])
        ->and(collect($filas)->firstWhere('busines_id', $porDireccion->id)['state'])->toBe(0);
});

it('con ids trae esas tiendas aunque no coincidan con la búsqueda', function () {
    $a = Tiendas::crear();
    $b = Tiendas::crear();
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson("/v1/admin/businesses/opciones?ids={$a->id},{$b->id}&buscar=zzz")
        ->assertOk()->json())->pluck('busines_id')->sort()->values()->all();

    expect($ids)->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('el límite por defecto es 20, el tope 50 y un límite inválido se rechaza', function () {
    for ($i = 0; $i < 21; $i++) {
        Tiendas::crear();
    }
    Sanctum::actingAs(Personas::con(4));

    expect($this->getJson('/v1/admin/businesses/opciones')->assertOk()->json())->toHaveCount(20)
        ->and(count($this->getJson('/v1/admin/businesses/opciones?limite=500')->assertOk()->json()))
        ->toBeLessThanOrEqual(50);
    $this->getJson('/v1/admin/businesses/opciones?limite=0')->assertUnprocessable();
    $this->getJson('/v1/admin/businesses/opciones?ids=1;drop')->assertUnprocessable();
});

it('pide el módulo de negocios', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'servicio-al-cliente']));

    $this->getJson('/v1/admin/businesses/opciones')->assertForbidden();
});

it('la ficha trae los pedidos y las ventas igual que el listado', function () {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e), $e->domi);
    Sanctum::actingAs(Personas::con(4));

    $ficha = $this->getJson("/v1/admin/businesses/{$e->negocio->id}")->assertOk()->json();
    $fila = collect($this->getJson('/v1/admin/businesses')->assertOk()->json())
        ->firstWhere('busines_id', $e->negocio->id);

    expect($ficha['orders_count'])->toBe(1)
        ->and($ficha['orders_count'])->toBe($fila['orders_count'])
        ->and($ficha['revenue'])->toBe($fila['revenue']);
});

it('opciones no cae en la ficha y un id que no es número no llega al controlador', function () {
    Sanctum::actingAs(Personas::con(4));

    expect(array_is_list($this->getJson('/v1/admin/businesses/opciones')->assertOk()->json()))->toBeTrue();
    $this->getJson('/v1/admin/businesses/abc')->assertNotFound();
    $this->putJson('/v1/admin/businesses/abc', ['name' => 'x'])->assertNotFound();
});

it('la ficha trae el logo como el listado: la foto principal manda sobre la columna', function () {
    $negocio = Tiendas::crear(['logo' => 'https://ejemplo.test/viejo.png']);
    DB::table('media_files')->insert([
        'entity_type' => 'negocios', 'entity_id' => $negocio->id, 'type' => 'logo',
        'object_key' => 'negocios/logo-nuevo.png', 'is_primary' => true,
    ]);
    Sanctum::actingAs(Personas::con(4));

    $ficha = $this->getJson("/v1/admin/businesses/{$negocio->id}")->assertOk()->json('logo');
    $fila = collect($this->getJson('/v1/admin/businesses')->assertOk()->json())->firstWhere('busines_id', $negocio->id);

    expect($ficha)->toContain('negocios/logo-nuevo.png')->and($ficha)->toBe($fila['logo']);
});
