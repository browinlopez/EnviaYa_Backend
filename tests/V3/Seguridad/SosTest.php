<?php

use App\Models\Operacion\SafetyIncident;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Se usa en las peores condiciones: sin GPS, sin motivo y apretado tres veces por el susto.

function domiciliarioConSos(): User
{
    $u = Personas::con(3);
    $u->forceFill(['phone' => '3002464966'])->save();

    return $u->fresh();
}

/** @return array{0: User, 1: int} */
function tenderoConSos(): array
{
    [$u, $negocio] = Tiendas::conDueno(['name' => 'Tienda de la esquina']);

    return [$u, (int) $negocio->getKey()];
}

function alertasDe(User $u)
{
    return SafetyIncident::where('reported_by', $u->user_id);
}

test('un SOS sin coordenadas y sin motivo entra igual', function () {
    $u = domiciliarioConSos();

    Sanctum::actingAs($u);
    $r = $this->postJson('/v1/sos', []);

    $r->assertCreated()->assertJsonStructure(['message', 'id']);

    $i = SafetyIncident::find($r->json('id'));

    expect($i->type)->toBe('otro')
        ->and($i->severity)->toBe('grave')
        ->and($i->state)->toBe(SafetyIncident::ABIERTO)
        ->and($i->latitude)->toBeNull()
        ->and($i->description)->toContain('3002464966');
});

test('el SOS del domiciliario queda colgado de su ficha', function () {
    $u = domiciliarioConSos();
    $suyo = DB::table('couriers')->where('user_id', $u->user_id)->value('id');

    Sanctum::actingAs($u);
    $r = $this->postJson('/v1/sos', [
        'latitude' => 10.9685,
        'longitude' => -74.7813,
    ]);

    $i = SafetyIncident::find($r->json('id'));

    expect((int) $i->domiciliary_id)->toBe((int) $suyo)
        ->and($i->business_id)->toBeNull()
        ->and($i->location)->toBe('10.968500, -74.781300'); // en texto, lo único que lee el panel
});

test('el SOS del tendero dice de qué tienda salió', function () {
    [$u, $negocio] = tenderoConSos();

    Sanctum::actingAs($u);
    $r = $this->postJson('/v1/sos', ['type' => 'extorsion']);

    $i = SafetyIncident::find($r->json('id'));

    expect((int) $i->business_id)->toBe($negocio)
        ->and($i->domiciliary_id)->toBeNull()
        ->and($i->type)->toBe('extorsion');
});

test('tres toques seguidos son una sola alerta, con la última posición', function () {
    $u = domiciliarioConSos();
    Sanctum::actingAs($u);

    $primero = $this->postJson('/v1/sos', [
        'latitude' => 10.9685, 'longitude' => -74.7813,
    ])->assertCreated()->json('id');

    $segundo = $this->postJson('/v1/sos', [
        'latitude' => 10.9700, 'longitude' => -74.7800,
    ])->assertOk()->json('id');

    $this->postJson('/v1/sos', [])->assertOk();

    expect($segundo)->toBe($primero)
        ->and(alertasDe($u)->count())->toBe(1);

    // Se movió, y eso sí se guarda: es lo único que cambió.
    expect(SafetyIncident::find($primero)->location)->toBe('10.970000, -74.780000');
});

test('pasada la ventana, un SOS nuevo es un SOS nuevo', function () {
    $u = domiciliarioConSos();
    Sanctum::actingAs($u);

    $viejo = $this->postJson('/v1/sos', [])->json('id');

    SafetyIncident::find($viejo)->forceFill(['created_at' => now()->subMinutes(10)])->save();

    $nuevo = $this->postJson('/v1/sos', [])->assertCreated()->json('id');

    expect($nuevo)->not->toBe($viejo)
        ->and(alertasDe($u)->count())->toBe(2);
});

test('la hoja de después cambia el motivo de la propia alerta', function () {
    $u = domiciliarioConSos();
    Sanctum::actingAs($u);
    $id = $this->postJson('/v1/sos', [])->json('id');

    $this->patchJson("/v1/sos/{$id}", ['type' => 'robo'])->assertOk();

    $i = SafetyIncident::find($id);

    expect($i->type)->toBe('robo')
        ->and($i->description)->toContain('Motivo indicado: robo');
});

test('no se puede afinar la alerta de otra persona', function () {
    $mia = domiciliarioConSos();
    $suya = domiciliarioConSos();

    Sanctum::actingAs($suya);
    $id = $this->postJson('/v1/sos', [])->json('id');

    Sanctum::actingAs($mia);
    $this->patchJson("/v1/sos/{$id}", ['type' => 'robo'])->assertForbidden();

    expect(SafetyIncident::find($id)->type)->toBe('otro');
});

test('una alerta que el equipo ya tocó no la cambia el teléfono', function () {
    $u = domiciliarioConSos();
    Sanctum::actingAs($u);
    $id = $this->postJson('/v1/sos', [])->json('id');

    SafetyIncident::find($id)->forceFill(['state' => SafetyIncident::EN_INVESTIGACION])->save();

    $this->patchJson("/v1/sos/{$id}", ['type' => 'robo'])->assertStatus(409);
});

test('el motivo se limita a los que ofrece la hoja', function () {
    $u = domiciliarioConSos();
    Sanctum::actingAs($u);
    $id = $this->postJson('/v1/sos', [])->json('id');

    // Existe en el vocabulario de la tabla, pero el teléfono no lo ofrece.
    $this->patchJson("/v1/sos/{$id}", ['type' => 'condicion_insegura'])
        ->assertStatus(422);
});

test('el comprador no tiene SOS', function () {
    $u = Personas::con(1);

    Sanctum::actingAs($u);
    $this->postJson('/v1/sos', [])->assertForbidden();

    expect(alertasDe($u)->count())->toBe(0);
});

test('sin sesión no se manda nada', function () {
    $this->postJson('/v1/sos', [])->assertUnauthorized();
});

test('unas coordenadas imposibles no entran', function () {
    $u = domiciliarioConSos();

    Sanctum::actingAs($u);
    $this->postJson('/v1/sos', ['latitude' => 999, 'longitude' => 0])
        ->assertStatus(422);
});
