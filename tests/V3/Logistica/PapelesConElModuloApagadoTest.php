<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function subirLicencia(object $prueba, int $domi): TestResponse
{
    config(['filesystems.disks.r2.key' => 'k', 'filesystems.disks.r2.secret' => 's', 'filesystems.disks.r2.endpoint' => 'https://r2.test']);
    Storage::fake('r2');

    return $prueba->post("/v1/negocio/domiciliarios/{$domi}/documentos", [
        'type' => 'licencia', 'file' => UploadedFile::fake()->create('licencia.pdf', 20, 'application/pdf'),
        'expires_at' => now()->addYear()->toDateString(),
    ], ['Accept' => 'application/json']);
}

it('con «Domiciliarios propios» apagado la tienda no sube papeles, pero sigue viendo su flota', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    DB::table('business_disabled_modules')->insert(['business_id' => $e->negocio->id, 'module' => 'domiciliarios']);

    Flota::como($e->dueno);
    subirLicencia($this, $domi)->assertForbidden()->assertJsonPath('code', 'modulo_apagado')
        ->assertJsonPath('message', 'Este módulo está apagado para tu tienda. Escríbenos si lo necesitas.');
    expect(DB::table('courier_documents')->where('courier_id', $domi)->where('type', 'license')->exists())->toBeFalse();

    // Ver la lista, la ficha y el rendimiento se queda abierto a propósito.
    $this->getJson('/v1/negocio/domiciliarios')->assertOk();
    $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertOk();
    $this->getJson('/v1/negocio/domiciliarios/rendimiento')->assertOk();
});

it('con el módulo encendido la tienda sube los papeles de su domiciliario', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);

    Flota::como($e->dueno);
    subirLicencia($this, $domi)->assertCreated();
    expect(DB::table('courier_documents')->where('courier_id', $domi)->value('type'))->toBe('license');
});
