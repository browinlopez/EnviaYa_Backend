<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function papelVigente(int $domiciliario, string $tipo, ?string $vence = '+1 year'): void
{
    DB::table('courier_documents')->insert([
        'courier_id' => $domiciliario, 'type' => $tipo, 'status' => 1,
        'expiration_date' => $vence === null ? null : now()->modify($vence)->toDateString(),
    ]);
}

it('el que dio de alta la tienda no recibe pedidos sin acuerdo ni papeles vigentes', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    DB::table('couriers')->where('id', $domi)->update(['registered_by_business_id' => $e->negocio->id]);
    Ajustes::guardar(['operacion.exigir_documentos_domiciliario' => true], null);
    $id = Flota::aceptado($e);

    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertStatus(422)
        ->assertJsonPath('reason', 'papeles_incompletos')
        ->assertJsonPath('faltan', ['acuerdo', 'cedula', 'licencia', 'soat']);

    // La tienda sube la licencia desde su panel; queda en la V3 con su tipo en inglés.
    config(['filesystems.disks.r2.key' => 'k', 'filesystems.disks.r2.secret' => 's', 'filesystems.disks.r2.endpoint' => 'https://r2.test']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn (string $ruta) => 'https://r2.test/'.$ruta);
    Flota::como($e->dueno);
    $this->post("/v1/negocio/domiciliarios/{$domi}/documentos", [
        'type' => 'licencia', 'file' => UploadedFile::fake()->create('licencia.pdf', 20, 'application/pdf'),
        'expires_at' => now()->addYear()->toDateString(),
    ], ['Accept' => 'application/json'])->assertCreated();
    expect(DB::table('courier_documents')->where('courier_id', $domi)->value('type'))->toBe('license');

    // Un SOAT vencido no cuenta.
    papelVigente($domi, 'identity_document', null);
    papelVigente($domi, 'soat', '-1 day');
    DB::table('couriers')->where('id', $domi)->update(['contract_signed_at' => now()]);
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertStatus(422)
        ->assertJsonPath('faltan', ['soat']);

    $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertOk()
        ->assertJsonPath('despacho.bloqueado', true)->assertJsonPath('despacho.faltan', ['soat']);

    papelVigente($domi, 'soat');
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk()->assertJsonPath('order.state', 3);
});

it('apagada la exigencia (por defecto), el de alta por tienda recibe pedidos sin papeles', function () {
    Ajustes::guardar(['operacion.exigir_documentos_domiciliario' => false], null);
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    DB::table('couriers')->where('id', $domi)->update(['registered_by_business_id' => $e->negocio->id]);
    $id = Flota::aceptado($e);

    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])
        ->assertOk()->assertJsonPath('order.state', 3);

    Flota::como($e->dueno);
    $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertOk()
        ->assertJsonPath('despacho.bloqueado', false)
        ->assertJsonPath('despacho.faltan', ['acuerdo', 'cedula', 'licencia', 'soat']);
});

it('con el tope de efectivo lleno no se despacha contra entrega hasta que entregue la plata', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $primero = Flota::despachado($e, unidades: 2);
    Flota::entregar($e, $primero, $e->domi);
    $encima = (int) DB::table('sales')->where('id', $primero)->value('total');

    DB::table('businesses')->where('id', $e->negocio->id)->update(['max_courier_cash' => $encima + 1000]);
    $segundo = Flota::aceptado($e, 1);

    $e->mover($e->dueno, $segundo, 3, ['user_id' => $e->domi->getKey()])->assertStatus(422)
        ->assertJsonPath('reason', 'cash_limit_reached')
        ->assertJsonPath('cash_now', $encima);

    Flota::como($e->dueno);
    $this->getJson('/v1/negocio/domiciliarios')->assertOk()
        ->assertJsonPath('domiciliaries.0.cash_on_hand', $encima)
        ->assertJsonPath('domiciliaries.0.cash_room', 1000);

    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => $encima], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('saldo', 0);

    $e->mover($e->dueno, $segundo, 3, ['user_id' => $e->domi->getKey()])->assertOk()->assertJsonPath('order.state', 3);
});
