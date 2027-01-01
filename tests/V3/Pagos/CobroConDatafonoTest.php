<?php

declare(strict_types=1);

use App\Events\PagoConDatafono;
use App\Jobs\EnviarAvisoPush;
use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\MediosDePago;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Ajustes::olvidar();
    MediosDePago::olvidar();
    Datafono::falso();
});

function pagoVivo(int $venta): object
{
    return DB::table('payments')->where('sale_id', $venta)->orderByDesc('id')->first();
}

it('el domiciliario manda el cobro a su datáfono con la referencia del pedido y el aviso firmado lo deja pagado', function () {
    Ajustes::guardar(['pasarela.bold_datafono_porcentaje' => 0.03, 'pasarela.bold_datafono_fijo' => 0], null);
    $e = Pedidos::armar();
    $datafono = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated()
        ->assertJsonPath('order_id', $id)
        ->assertJsonPath('cobro.status', 'pending')
        ->assertJsonPath('cobro.paid', false)
        ->assertJsonPath('cobro.reference', "DAT-{$id}")
        ->assertJsonPath('cobro.datafono.id', $datafono)
        ->assertJsonPath('datafonos.0.serial', 'SERIAL-A');

    expect(Datafono::$enviados)->toHaveCount(1)
        ->and(Datafono::$enviados[0])->toMatchArray([
            'reference' => "DAT-{$id}", 'terminal_serial' => 'SERIAL-A', 'terminal_model' => 'N86', 'payment_method' => 'PAY_BY_QR_BOLD',
            'user_email' => 'cuenta@vecipaya.test',
        ])
        ->and(Datafono::$enviados[0]['amount'])->toMatchArray(['currency' => 'COP', 'total_amount' => (int) $total, 'tip_amount' => 0])
        ->and(DB::table('payments')->where('sale_id', $id)->where('payment_method_id', 1)->value('status'))->toBe('cancelled');

    // Pedirlo otra vez no manda otro cobro: Bold no deja retirarlo del datáfono.
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();
    expect(Datafono::$enviados)->toHaveCount(1);

    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk()->assertJsonPath('resultado', 'cobrado');

    $pago = pagoVivo($id);
    expect($pago)->toMatchArray(['payment_method_id' => 8, 'status' => 'succeeded', 'provider_payment_id' => "PAY-DAT-{$id}"])
        ->and((float) $pago->gateway_fee)->toBe(round($total * 0.03, 2));
    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro.paid', true);

    // El datáfono no deja efectivo a cargo del domiciliario.
    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0)
        ->and(Pedidos::enLaV3($id)->status)->toBe('completed');
});

it('mientras el datáfono no paga la entrega espera, y volver a efectivo la destraba', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk();
    expect(OrdersSales::find($id)->payment_state)->toBe('pending_online');

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertStatus(422);
    expect(Pedidos::enLaV3($id)->status)->toBe('confirmed');

    Flota::como($e->domi);
    $this->deleteJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('payment_method_id', 1);
    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(1);
});

it('un aviso repetido no cobra dos veces ni le vuelve a sonar al domiciliario', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk();
    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk()->assertJsonPath('duplicated', true);
    // Otro aviso con otro `id` pero el mismo cobro de Bold.
    $otro = [...Datafono::aviso("DAT-{$id}"), 'id' => 'evt-otro'];
    Datafono::avisar($otro)->assertOk()->assertJsonPath('duplicated', true);

    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->domi->getKey())->where('type', 'pago_datafono_aprobado')->count())->toBe(1);
});

it('si el datáfono rechaza, el pedido vuelve a efectivo y el reenvío lleva otra referencia', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    Datafono::avisar(Datafono::aviso("DAT-{$id}", 'SALE_REJECTED'))->assertOk()->assertJsonPath('resultado', 'rechazado');

    expect(pagoVivo($id))->toMatchArray(['payment_method_id' => 1, 'status' => 'pending'])
        ->and(DB::table('notifications')->where('user_id', $e->domi->getKey())->where('type', 'pago_datafono_rechazado')
            ->value('message'))->toBe("El datáfono rechazó el pago del pedido #{$id}");

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated()->assertJsonPath('cobro.reference', "DAT-{$id}-2");
    expect(Datafono::$enviados[1]['reference'])->toBe("DAT-{$id}-2");
});

it('si se volvió a efectivo y el cliente igual pagó en el datáfono, el pago vale', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();
    $this->deleteJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk();

    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk()->assertJsonPath('resultado', 'cobrado');

    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->value('payment_method_id'))->toBe(8)
        ->and(DB::table('payments')->where('sale_id', $id)->where('status', 'pending')->count())->toBe(0);
    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0);
});

it('quien lleva varios escoge con cuál cobrar, y el de otro domiciliario no le sirve', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $delOtro = Datafono::guardar($e->negocio->id, 'SERIAL-A', $otro);
    Datafono::guardar($e->negocio->id, 'SERIAL-C', $e->domi);
    $propio = Datafono::guardar($e->negocio->id, 'SERIAL-B', $e->domi);

    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertStatus(422)
        ->assertJsonPath('reason', 'escoger_datafono')->assertJsonCount(2, 'datafonos');
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono", ['datafono_id' => $delOtro])->assertStatus(409);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono", ['datafono_id' => $propio])->assertCreated();
    expect(Datafono::$enviados[0]['terminal_serial'])->toBe('SERIAL-B');

    // El otro domiciliario lleva uno solo: se usa ese sin preguntar.
    $suyo = Datafono::enCamino($e, $otro, 1);
    Flota::como($otro);
    $this->postJson("/v1/domiciliaries/pedidos/{$suyo}/cobro-datafono")->assertCreated()->assertJsonPath('cobro.datafono.id', $delOtro);
    expect(Datafono::$enviados[1]['terminal_serial'])->toBe('SERIAL-A');
});

it('al aprobarse, al domiciliario de la entrega le llegan el evento y la push; a otro domiciliario no', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    Datafono::guardar($e->negocio->id, 'SERIAL-B', $otro);
    $id = Datafono::enCamino($e);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    Event::fake([PagoConDatafono::class]);
    Queue::fake();
    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk();

    $texto = "Pago recibido con datáfono · Pedido #{$id} · $".number_format($total, 0, ',', '.').' · ya puedes entregar';
    Event::assertDispatched(PagoConDatafono::class, fn (PagoConDatafono $ev) => $ev->broadcastOn()->name === 'private-App.Models.User.'.$e->domi->getKey()
        && $ev->broadcastAs() === 'datafono.pago' && $ev->broadcastWith()['paid'] === true
        && $ev->broadcastWith()['order_id'] === $id && $ev->broadcastWith()['message'] === $texto);
    Event::assertNotDispatched(PagoConDatafono::class, fn (PagoConDatafono $ev) => $ev->userId === $otro->getKey());

    Queue::assertPushed(EnviarAvisoPush::class, fn (EnviarAvisoPush $j) => (int) $j->userId === $e->domi->getKey()
        && $j->datos['tipo'] === 'pago_datafono_aprobado' && $j->datos['order_id'] === (string) $id
        && $j->titulo === 'Pago recibido con datáfono' && $j->cuerpo === $texto);
    Queue::assertNotPushed(EnviarAvisoPush::class, fn (EnviarAvisoPush $j) => (int) $j->userId === $otro->getKey());
});

it('la tienda cobra desde el panel con el datáfono de su domiciliario, y otra tienda no puede', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro', null)
        ->assertJsonPath('datafonos.0.serial', 'SERIAL-A');
    $this->postJson("/v1/negocio/pedidos/{$id}/cobro-datafono")->assertCreated()->assertJsonPath('cobro.status', 'pending');
    $this->getJson("/v1/negocio/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro.reference', "DAT-{$id}");

    [$otroDueno] = Tiendas::conDueno();
    Sanctum::actingAs($otroDueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/cobro-datafono")->assertNotFound();
    $this->deleteJson("/v1/negocio/pedidos/{$id}/cobro-datafono")->assertNotFound();

    // El domiciliario de otra entrega tampoco.
    Flota::como(Flota::otroDomi($e->negocio));
    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertNotFound();
});

it('si Bold dice que el datáfono no está conectado, el pedido sigue en efectivo', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Datafono::$error = 'AP004';

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertStatus(422)
        ->assertJsonPath('reason', 'bold')->assertJsonPath('message', fn (string $m) => str_contains($m, 'Conexiones API'));

    expect(pagoVivo($id))->toMatchArray(['payment_method_id' => 1, 'status' => 'pending']);
});

it('el aviso vale firmado con la llave del datáfono o la del botón, y con otra no', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    Datafono::avisar(Datafono::aviso("DAT-{$id}"), 'una-llave-cualquiera')->assertStatus(400);
    expect(pagoVivo($id)->status)->toBe('pending');
    Datafono::avisar(Datafono::aviso("DAT-{$id}"), Bold::SECRETO)->assertOk()->assertJsonPath('resultado', 'cobrado');
});

it('si el aviso no llega, la consulta de respaldo a Bold lo cobra pasado un rato', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();
    Datafono::$notificaciones["DAT-{$id}"] = [Datafono::aviso("DAT-{$id}")];

    // Recién enviado no se le pregunta a Bold: pide no usar la consulta de más.
    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro.paid', false);

    $this->travel(30)->seconds();
    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertOk()->assertJsonPath('cobro.paid', true);
});

it('el pedido con datáfono desde la app queda por cobrar en la puerta, y solo se ofrece encendido', function () {
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);

    Sanctum::actingAs($e->vecino);
    expect(collect($this->getJson('/v1/paymentMethods')->assertOk()->json())->pluck('methods_id'))->not->toContain(8);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 8])->assertStatus(422);

    DB::table('payment_methods')->where('id', 8)->update(['status' => 1]);
    MediosDePago::olvidar();
    Sanctum::actingAs($e->vecino);
    expect(collect($this->getJson('/v1/paymentMethods')->assertOk()->json())->pluck('methods_id'))->toContain(8);

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 8])->assertCreated()->json('order.order_id');
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(pagoVivo($id))->toMatchArray(['payment_method_id' => 8, 'status' => 'pending', 'payment_intent_id' => null]);

    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();

    // Rechazado vuelve a «datáfono por cobrar», no a efectivo: así lo pidió el cliente.
    Datafono::avisar(Datafono::aviso("DAT-{$id}", 'SALE_REJECTED'))->assertOk();
    expect(pagoVivo($id))->toMatchArray(['payment_method_id' => 8, 'status' => 'pending', 'payment_intent_id' => null]);
});
