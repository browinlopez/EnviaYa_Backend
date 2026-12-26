<?php

declare(strict_types=1);

use App\Models\Marketing\Promoter;
use App\Models\Marketing\PromoterDownload;
use App\Services\CustodiaDeEfectivo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

// Lo que la auditoría pidió ver de la plata: canales, datáfonos, consignaciones y más.

afterEach(fn () => Carbon::setTestNow());

// La venta cerrada no se edita: el domicilio gratis sale de un cupón de envío de VeciPa'Ya.
function entregadoConCuponDeEnvio(Pedidos $e, ?string $cupon): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], $cupon ? ['coupon_code' => $cupon] : [])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $id, $e->domi);

    return $id;
}

it('muestra lo que costaron los domicilios gratis en el periodo, por tienda y por pedido', function () {
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/marketing/coupons', ['code' => 'ENVIOGRATIS', 'type' => 'free_shipping', 'value' => 0,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString()])->assertCreated();
    $e = Pedidos::armar();
    $gratis = entregadoConCuponDeEnvio($e, 'ENVIOGRATIS');
    entregadoConCuponDeEnvio($e, null);
    $rebaja = (float) DB::table('sales')->where('id', $gratis)->value('delivery_subsidy');
    $hoy = now('America/Bogota')->toDateString();

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/payments/domicilios-gratis?page=1&desde={$hoy}&hasta={$hoy}")->assertOk();

    expect($rebaja)->toBeGreaterThan(0.0)
        ->and($r->json('meta.total'))->toBe(1)
        ->and($r->json('data.0.order_id'))->toBe($gratis)
        ->and((float) $r->json('summary.total'))->toBe($rebaja)
        ->and($r->json('summary.pedidos'))->toBe(1)
        ->and($r->json('summary.porTienda.0'))->toMatchArray(['business_id' => $e->negocio->id, 'pedidos' => 1]);

    $this->getJson('/v1/admin/payments/domicilios-gratis?page=1&desde=2030-01-01&hasta=2030-01-31')->assertOk()
        ->assertJsonPath('meta.total', 0)->assertJsonPath('summary.total', 0);
    Sanctum::actingAs(Personas::con(4, ['area' => 'sst']));
    $this->getJson('/v1/admin/payments/domicilios-gratis')->assertForbidden();
});

it('Pagos separa Bold por canal y suma cada uno', function () {
    Bold::falso();
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($venta))->assertOk();
    $monto = (float) DB::table('payments')->where('sale_id', $venta)->where('status', 'succeeded')->value('amount');

    Sanctum::actingAs(Personas::con(4));
    $base = "/v1/admin/payments?page=1&business_id={$e->negocio->id}";
    $r = $this->getJson("{$base}&channel=qr")->assertOk()->assertJsonPath('meta.total', 1);

    expect((float) $r->json('summary.porCanal.qr.monto'))->toBe($monto)
        ->and($r->json('summary.porCanal.qr.n'))->toBe(1)
        ->and($r->json('summary.porCanal.datafono.n'))->toBe(0)
        ->and((float) $r->json('summary.monto'))->toBe($monto);
    // A VeciPa'Ya le queda el total menos lo de la tienda, lo del domiciliario y lo que se queda Bold.
    $fila = $r->json('data.0');
    expect((float) $fila['reparto_vecipaya'])->toBe(round((float) $fila['total'] - (float) $fila['reparto_negocio']
        - (float) $fila['domiciliary_fee'] - (float) $fila['gateway_fee'], 2));
    $this->getJson("{$base}&channel=datafono")->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson("{$base}&channel=enlace")->assertOk()->assertJsonPath('meta.total', 0);
});

it('el cuadre con Bold concilia el datáfono y lo separa por canal', function () {
    Datafono::falso();
    config(['mail.default' => 'array', 'alertas.correo' => ['alertas@vecipaya.test']]);
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    $id = Datafono::enCamino($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-datafono")->assertCreated();
    Datafono::avisar(Datafono::aviso("DAT-{$id}"))->assertOk();
    Datafono::$notificaciones["DAT-{$id}"] = [Datafono::aviso("DAT-{$id}")];

    $this->artisan('pagos:cuadrar-bold', ['--fecha' => now()->toDateString()])->assertSuccessful();

    expect(DB::table('reconciliation_items')->pluck('kind', 'external_reference')->all())->toBe(["DAT-{$id}" => 'matched']);
    Sanctum::actingAs(Personas::con(4));
    $dia = (int) $this->getJson('/v1/admin/payments/cuadres')->assertOk()->assertJsonPath('por_canal.datafono.renglones', 1)->json('data.0.id');
    $this->getJson("/v1/admin/payments/cuadres/{$dia}?canal=datafono")->assertOk()
        ->assertJsonPath('data.0.canal', 'datafono')->assertJsonPath('por_canal.datafono.pendientes', 0);
    $this->getJson("/v1/admin/payments/cuadres/{$dia}?canal=qr")->assertOk()->assertJsonCount(0, 'data');

    // Bold liquidó otro monto: la diferencia sale para revisar, como en los pagos en línea.
    Datafono::$notificaciones["DAT-{$id}"] = [Datafono::aviso("DAT-{$id}", 'SALE_APPROVED', 1.0)];
    $this->artisan('pagos:cuadrar-bold', ['--fecha' => now()->toDateString()])->assertSuccessful();
    expect(DB::table('reconciliation_items')->value('kind'))->toBe('amount_mismatch');
});

it('el panel ve los datáfonos de la tienda y los del domiciliario, sin poder cambiarlos', function () {
    $e = Pedidos::armar();
    $id = Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);
    Datafono::guardar($e->negocio->id, 'SERIAL-B');
    $domi = Flota::domiId($e->domi);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/businesses/{$e->negocio->id}/datafonos")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.serial', 'SERIAL-A')
        ->assertJsonPath('data.0.domiciliarios.0.id', $domi)->assertJsonPath('data.1.domiciliarios', []);
    $this->getJson("/v1/admin/domiciliaries/{$domi}/datafonos")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.business_id', $e->negocio->id);
    $this->getJson('/v1/admin/businesses/999999/datafonos')->assertNotFound();

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $this->getJson("/v1/admin/domiciliaries/{$domi}/datafonos")->assertForbidden();
});

it('lista las consignaciones por fechas, estado y domiciliario, con sus totales', function () {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e), $e->domi);
    $domi = Flota::domiId($e->domi);
    $custodia = app(CustodiaDeEfectivo::class);
    $custodia->confirmarDeposito($custodia->declararDeposito($domi, ['amount' => 2000, 'reference' => 'BAN-1']), $e->dueno->getKey());
    $custodia->declararDeposito($domi, ['amount' => 1000, 'reference' => 'BAN-2']);
    $custodia->declararDeposito($domi, ['amount' => 700, 'deposited_at' => now()->subMonths(2)]);
    $hoy = now('America/Bogota')->toDateString();

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/cash-deposits?page=1&desde={$hoy}&hasta={$hoy}")->assertOk();
    expect($r->json('meta.total'))->toBe(2)
        ->and($r->json('summary'))->toMatchArray(['n' => 2, 'total' => 3000, 'confirmado' => 2000, 'pendiente' => 1000])
        ->and(collect($r->json('data'))->pluck('state')->sort()->values()->all())->toBe(['confirmada', 'pendiente']);

    $this->getJson("/v1/admin/cash-deposits?page=1&state=confirmada&domiciliary_id={$domi}")->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.reference', 'BAN-1')->assertJsonPath('data.0.canal', 'consignacion');
    $this->getJson('/v1/admin/cash-deposits?page=1&desde=ayer')->assertStatus(422);
    // Sin página sigue la lista de antes, la que usa la pantalla para los pendientes.
    $this->getJson('/v1/admin/cash-deposits?state=pendiente')->assertOk()->assertJsonCount(2, 'data');
});

it('el impulsador ve solo sus cortes y lo que tiene por cobrar', function () {
    $u = Personas::con(4, ['area' => 'impulsadores']);
    $suyo = Promoter::create(['name' => 'Ana Impulsa', 'code' => 'IMP555', 'status' => 1, 'user_id' => $u->getKey()]);
    $otro = Promoter::create(['name' => 'Otro', 'code' => 'IMP556', 'status' => 1]);
    foreach ([$suyo, $suyo, $otro] as $p) {
        PromoterDownload::create(['promoter_id' => $p->id, 'user_id' => Personas::con(1)->getKey(), 'amount' => 2500, 'via' => 'codigo']);
    }
    DB::table('promoter_payouts')->insert(['promoter_id' => $otro->id, 'period_from' => now()->toDateString(),
        'period_to' => now()->toDateString(), 'downloads_count' => 1, 'total' => 9000, 'status' => 'pendiente']);

    Sanctum::actingAs($u);
    $this->getJson('/v1/admin/comercial/captacion/mis-pagos')->assertOk()
        ->assertJsonPath('por_cobrar.descargas', 2)->assertJsonPath('por_cobrar.total', 5000)
        ->assertJsonPath('por_pagar', 0)->assertJsonPath('cortes', [])
        ->assertJsonPath('datos_de_pago_completos', false);
    $this->getJson('/v1/admin/comercial/pagos')->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'impulsadores']));
    $this->getJson('/v1/admin/comercial/captacion/mis-pagos')->assertNotFound();
});
