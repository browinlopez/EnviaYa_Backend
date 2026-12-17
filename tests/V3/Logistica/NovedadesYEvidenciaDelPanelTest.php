<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function panelConFotosSimuladas(): void
{
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc']]])]);
    config(['filesystems.disks.r2.key' => 'clave-de-prueba']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn (string $ruta) => 'https://r2.test/'.$ruta);
}

it('la central ve la novedad con su motivo y la filtra por estado', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e, unidades: 1);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta', 'latitude' => 4.6, 'longitude' => -74.1])
        ->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/delivery-issues')->assertOk()->json('data'))->firstWhere('order_id', $id);

    expect($fila['reason_label'])->toBe('El cliente no contesta')
        ->and($fila['return_received_at'])->toBeNull();

    $recibidas = collect($this->getJson('/v1/admin/delivery-issues?estado=recibida')->assertOk()->json('data'));
    expect($recibidas->firstWhere('order_id', $id))->toBeNull();

    $this->getJson('/v1/admin/delivery-issues?motivo=inventado')->assertStatus(422);
});

it('la evidencia trae la foto firmada y las pruebas de la entrega', function () {
    panelConFotosSimuladas();
    $e = Pedidos::armar();
    $id = Flota::aceptado($e, 1);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    $this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => UploadedFile::fake()->image('puerta.jpg')])
        ->assertCreated();
    Flota::entregar($e, $id, $e->domi);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/orders/{$id}/evidencia")->assertOk();

    expect($r->json('foto.url'))->toStartWith('https://r2.test/')
        ->and(collect($r->json('pruebas'))->pluck('proof_type')->all())->toBe(['pin_verified', 'photo'])
        ->and($r->json('novedad'))->toBeNull();

    $this->getJson('/v1/admin/orders/999999999/evidencia')->assertNotFound();
});

it('un comprador no ve las novedades', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/delivery-issues')->assertForbidden();
});
