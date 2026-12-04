<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// La forma del 422 la leen la app y los paneles: se fija antes de mover la validación.

function administradorConModulos(array $modulos): User
{
    $area = Area::create([
        'code' => 'ent_'.substr(md5(implode(',', $modulos)), 0, 8),
        'name' => 'Área de prueba',
        'state' => 1,
    ]);

    $area->guardarPermisos(
        collect($modulos)->mapWithKeys(fn ($m) => [$m => ['view' => true, 'manage' => true]])->all(),
    );

    $u = Personas::con(4, ['area' => $area->code]);

    Sanctum::actingAs($u);

    return $u;
}

function conjuntoParaElPanel(string $nombre): int
{
    return (int) DB::table('residential_complexes')->insertGetId(['name' => $nombre]);
}

test('corregir una categoria exige scope, id y nombre', function () {
    administradorConModulos(['categorias', 'categorias-negocio']);

    $this->putJson('/v1/admin/categories', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['scope', 'id', 'name']);
});

test('un scope desconocido lo para el middleware, no la validacion', function () {
    // EnsureCategoryAccess resuelve el scope antes que la regla in: si eso cambia, hay que decidir.
    administradorConModulos(['categorias', 'categorias-negocio']);

    $this->putJson('/v1/admin/categories', ['scope' => 'inventado', 'id' => 1, 'name' => 'X'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'No existe un catálogo de categorías "inventado".')
        ->assertJsonMissingPath('errors.scope');
});

test('corregir una categoria de negocio que existe devuelve 200', function () {
    administradorConModulos(['categorias', 'categorias-negocio']);

    $id = DB::table('business_categories')->insertGetId(['name' => 'Ferretería']);

    $this->putJson('/v1/admin/categories', [
        'scope' => 'business', 'id' => $id, 'name' => 'Ferretería y pinturas',
    ])->assertOk();

    expect(DB::table('business_categories')->where('id', $id)->value('name'))
        ->toBe('Ferretería y pinturas');
});

test('borrar una categoria exige scope e id', function () {
    administradorConModulos(['categorias', 'categorias-negocio']);

    $this->deleteJson('/v1/admin/categories', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['scope', 'id']);
});

test('borrar una categoria que no existe devuelve 404 y no 422', function () {
    // Un 422 haría que el panel marcara como mal escrito un campo correcto.
    administradorConModulos(['categorias', 'categorias-negocio']);

    $this->deleteJson('/v1/admin/categories', ['scope' => 'business', 'id' => 999999])
        ->assertStatus(404);
});

test('corregir un conjunto acepta un cuerpo parcial', function () {
    // El panel manda solo lo que cambió: un cuerpo parcial no es un error.
    administradorConModulos(['conjuntos']);

    $id = conjuntoParaElPanel('Alameda del Río');

    $this->putJson("/v1/admin/complexes/{$id}", ['name' => 'Alameda del Río II'])
        ->assertOk();

    expect(DB::table('residential_complexes')->where('id', $id)->value('name'))
        ->toBe('Alameda del Río II');
});

test('las coordenadas de un conjunto se validan dentro del mundo', function () {
    // Sin el tope, el conjunto se guarda fuera del mapa y nadie lo relaciona con esto.
    administradorConModulos(['conjuntos']);

    $id = conjuntoParaElPanel('Torres del Parque');

    $this->putJson("/v1/admin/complexes/{$id}", ['latitude' => 120, 'longitude' => -74.8])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude']);
});

test('el correo de un conjunto tiene que parecer un correo', function () {
    administradorConModulos(['conjuntos']);

    $id = conjuntoParaElPanel('Villa Campestre');

    $this->putJson("/v1/admin/complexes/{$id}", ['email' => 'esto-no-es-un-correo'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});
