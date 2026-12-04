<?php

declare(strict_types=1);

use App\Models\Area;
use App\Services\MediaService;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

function delEquipo(string $area, string $nivel = Area::NIVEL_GESTOR): void
{
    Sanctum::actingAs(Personas::con(4, ['area' => $area, 'nivel' => $nivel]));
}

it('un área ajena no puede ni ver los archivos de un negocio', function () {
    $negocio = Tiendas::crear();
    delEquipo('sst');

    $this->getJson("/v1/admin/media/negocios/{$negocio->id}")->assertForbidden()
        ->assertJsonPath('message', 'Los archivos de esta sección no son de tu área.');
});

it('quien solo consulta ve los archivos pero no los sube, borra ni cambia el principal', function () {
    $negocio = Tiendas::crear();
    delEquipo('comercial', Area::NIVEL_CONSULTA);

    $this->getJson("/v1/admin/media/negocios/{$negocio->id}")->assertOk();
    $this->deleteJson("/v1/admin/media/negocios/{$negocio->id}", ['id' => 1])->assertForbidden()
        ->assertJsonPath('message', 'Puedes consultar estos archivos, no modificarlos.');
    $this->postJson("/v1/admin/media/negocios/{$negocio->id}")->assertForbidden();
    $this->putJson("/v1/admin/media/negocios/{$negocio->id}/principal", ['id' => 1])->assertForbidden();
});

it('el gestor de su área pasa la puerta y se queda en la validación del archivo', function () {
    $negocio = Tiendas::crear();
    delEquipo('comercial');

    $this->postJson("/v1/admin/media/negocios/{$negocio->id}")->assertStatus(422);
});

it('cada entidad responde a su módulo: Marketing consulta negocios y no les cambia el logo', function () {
    $negocio = Tiendas::crear();
    delEquipo('marketing');

    $this->getJson("/v1/admin/media/negocios/{$negocio->id}")->assertOk();
    $this->postJson("/v1/admin/media/negocios/{$negocio->id}")->assertForbidden();
});

it('una entidad que no maneja archivos se distingue de un registro que no existe', function () {
    delEquipo('sistema');

    $this->getJson('/v1/admin/media/pedidos/1')->assertNotFound()
        ->assertJsonPath('message', 'Los registros de tipo "pedidos" no manejan archivos.');
    $this->getJson('/v1/admin/media/negocios/999999999')->assertNotFound()->assertJsonPath('message', 'El registro no existe.');
});

it('toda entidad con archivos declara qué módulo la manda', function () {
    $medios = app(MediaService::class);

    foreach (array_keys(MediaService::RAICES) as $entidad) {
        expect($medios->moduloDe($entidad))->not->toBeNull("la raíz «{$entidad}» no declara módulo");
    }
});
