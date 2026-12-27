<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\MediosDePago;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Ajustes::olvidar();
    MediosDePago::olvidar();
    Datafono::falso();
});

it('el cobro sale con el QR de Bold por defecto y, tras un rechazo, se reenvía con tarjeta', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated()
        ->assertJsonPath('cobro.medio', 'qr')
        ->assertJsonPath('cobro.message', fn (string $m) => str_contains($m, 'QR que sale en el datáfono'));
    expect(Datafono::$enviados[0]['payment_method'])->toBe('PAY_BY_QR_BOLD');

    Datafono::avisar(Datafono::aviso("DAT-{$id}", 'SALE_REJECTED'))->assertOk();

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono", ['medio' => 'tarjeta'])->assertCreated()
        ->assertJsonPath('cobro.medio', 'tarjeta')->assertJsonPath('cobro.reference', "DAT-{$id}-2");
    expect(Datafono::$enviados)->toHaveCount(2)
        ->and(Datafono::$enviados[1]['payment_method'])->toBe('POS');

    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro.medio', 'tarjeta');
});

it('la tienda también escoge tarjeta desde el panel', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/cobro-datafono", ['medio' => 'tarjeta'])->assertCreated()
        ->assertJsonPath('cobro.medio', 'tarjeta');
    expect(Datafono::$enviados[0]['payment_method'])->toBe('POS');
});

it('si ese medio no está activo en el datáfono lo dice claro y el pedido sigue en efectivo', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Datafono::$error = 'AP003';

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono", ['medio' => 'tarjeta'])->assertStatus(422)
        ->assertJsonPath('code', 'medio_no_activo')
        ->assertJsonPath('message', 'Ese medio no está activo en tu datáfono: actívalo en la app de Bold o cobra de la otra forma.');

    $ultimo = DB::table('payments')->where('sale_id', $id)->orderByDesc('id')->first();
    expect($ultimo)->toMatchArray(['payment_method_id' => 1, 'status' => 'pending']);
});

it('un medio que no es QR ni tarjeta no pasa', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono", ['medio' => 'nequi'])->assertStatus(422)
        ->assertJsonValidationErrors('medio');
    expect(Datafono::$enviados)->toBe([]);
});
