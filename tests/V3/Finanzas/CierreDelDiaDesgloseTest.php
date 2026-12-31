<?php

declare(strict_types=1);

use App\Models\Payment\PaymentIntent;
use App\Services\Ajustes;
use App\Services\ConfirmacionDePago;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

function entregarDelCierre(Pedidos $e, int $id): void
{
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
}

// Como FormaDePagoEnVivoTest: el pedido sale en efectivo y en la puerta se paga con QR.
function cobradoConQrEnLaPuerta(Pedidos $e): int
{
    Bold::falso();
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc']]])]);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::como($e->domi);
    test()->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();
    $intento = PaymentIntent::where('sale_id', $id)->firstOrFail();
    app(ConfirmacionDePago::class)->aplicar($intento, ['status' => 'APPROVED', 'transaction_id' => 'TX-'.$intento->id,
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP (Colombian Pesos)']]);
    Flota::entregar($e, $id, $e->domi);

    return $id;
}

// Un día con bono en efectivo, promoción de la tienda pagada con QR y una venta de mostrador.
/** @return array{0: Pedidos, 1: int, 2: int} */
function diaConBonoPromoYMostrador(): array
{
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);
    $e = Pedidos::armar();

    // Primera compra: 2 × 3.500 = 7.000, el bono pone el 20 % (1.400).
    $conBono = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    entregarDelCierre($e, $conBono);

    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated();

    // Segunda: ya sin bono, con la promoción de la tienda (1.400). Se cobró con QR en la puerta.
    $conPromo = cobradoConQrEnLaPuerta($e);

    // Mostrador: 3.500 − 700 de la promoción = 2.800 en efectivo.
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.total', 2800);

    return [$e, $conBono, $conPromo];
}

it('la cuenta del día explica lo que pagaron los clientes, lo que puso VeciPa\'Ya y cómo se pagó', function () {
    [$e, $conBono] = diaConBonoPromoYMostrador();
    expect(DB::table('sale_discounts')->where('sale_id', $conBono)->value('type'))->toBe('welcome');

    Sanctum::actingAs($e->dueno);
    $hoy = now()->toDateString();
    $c = $this->getJson("/v1/negocio/cuanto-te-queda?desde={$hoy}&hasta={$hoy}")->assertOk()->json();

    // La venta no cambia: 7.000 + 5.600 de la app y 2.800 del mostrador.
    expect((float) $c['ventas'])->toBe(15400.0)
        ->and((float) $c['pagado_por_clientes'])->toBe(14000.0)
        ->and((float) $c['puso_vecipaya'])->toBe(1400.0)
        ->and((float) $c['bono_bienvenida'])->toBe(1400.0)
        ->and((float) $c['otros_de_vecipaya'])->toBe(0.0)
        ->and($c['pedidos_con_bono'])->toBe(1)
        ->and((float) $c['promociones_tienda'])->toBe(2100.0)
        ->and(array_map('floatval', $c['formas_de_pago']))->toBe([
            'efectivo' => 5600.0, 'en_linea' => 5600.0, 'fiado' => 0.0, 'saldo_a_favor' => 0.0,
            'mostrador_efectivo' => 2800.0, 'mostrador_qr' => 0.0,
        ])
        // Lo que entra por el día: la venta menos la comisión, sin productos ni gastos.
        ->and((float) $c['te_entra'])->toBe(round(15400 - (float) $c['comision'], 2))
        // Lo de antes sigue igual para la app y Cuánto te queda.
        ->and((float) $c['queda'])->toBe(round((float) $c['margen'] - (float) $c['comision'] - (float) $c['gastos'], 2));
});

it('el bono no baja la comisión ni lo que se le liquida a la tienda', function () {
    [$e, $conBono] = diaConBonoPromoYMostrador();
    $v = DB::table('sales')->where('id', $conBono)->first(['subtotal', 'discount', 'platform_fee']);

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');
    $renglon = DB::table('settlement_items')->where('settlement_id', $liq)->where('sale_id', $conBono)->first();

    // En el corte el pedido vale los 7.000 enteros menos la comisión: el bono se le repone.
    expect((float) $renglon->discount)->toBe(0.0)
        ->and((float) $renglon->net)->toBe(round(7000 - (float) $v->platform_fee, 2));

    // La comisión va sobre los 7.000: el bono lo paga VeciPa'Ya, no la tienda.
    expect((float) $v->discount)->toBe(1400.0)
        ->and((float) $v->platform_fee)->toBe(round(7000 * (float) Ajustes::valor('operacion.comision_plataforma'), 2));
});

it('Pedidos, Ingresos y la cuenta dicen la misma venta de hoy con el bono aparte', function () {
    [$e, $conBono, $conPromo] = diaConBonoPromoYMostrador();
    Sanctum::actingAs($e->dueno);

    $stats = $this->getJson('/v1/negocio/me')->assertOk()->json('stats');
    expect((float) $stats['venta_hoy'])->toBe(15400.0)
        ->and((float) $stats['venta_hoy_app_clientes'])->toBe(11200.0)
        ->and((float) $stats['venta_hoy_puso_vecipaya'])->toBe(1400.0)
        ->and((float) $stats['venta_hoy_bono'])->toBe(1400.0)
        // Sin devoluciones ni conteo: el efectivo se esconde en el panel hasta contar la caja.
        ->and((float) $stats['venta_hoy_devuelto'])->toBe(0.0)
        ->and((float) $stats['venta_hoy_efectivo'])->toBe(8400.0)
        ->and($stats['caja_contada_hoy'])->toBeFalse();

    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk()->json();
    $medios = collect($ingresos['por_medio_hoy'])->pluck('total', 'medio')->map(fn ($t) => (float) $t)->all();
    expect((float) $ingresos['hoy'])->toBe(15400.0)
        ->and((float) $ingresos['hoy_puso_vecipaya'])->toBe(1400.0)
        ->and((float) $ingresos['hoy_devuelto'])->toBe(0.0)
        ->and((float) $ingresos['hoy_efectivo'])->toBe(8400.0)
        ->and($ingresos['hoy_caja_contada'])->toBeFalse()
        ->and($medios)->toEqual(['Efectivo' => 8400.0, 'Pagado en la app' => 5600.0, "Bono de VeciPa'Ya" => 1400.0])
        ->and(array_sum($medios))->toBe(15400.0);

    // Cada tarjeta del tablero dice cuánto puso VeciPa'Ya.
    $tablero = collect($this->getJson('/v1/negocio/pedidos?desde='.now()->toDateString())->assertOk()->json('orders'))
        ->keyBy('order_id');
    expect((float) $tablero[$conBono]['bono_bienvenida'])->toBe(1400.0)
        ->and((float) $tablero[$conBono]['puso_vecipaya'])->toBe(1400.0)
        ->and((float) $tablero[$conPromo]['puso_vecipaya'])->toBe(0.0);
});

// Recogido en efectivo con bono, efectivo por domiciliario ya entregado y QR en la puerta.
/** @return array{0: Pedidos, 1: array<string, int>} */
function diaConRecogidoEfectivoYQr(): array
{
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);
    $e = Pedidos::armar();

    // Recogido y primera compra: 7.000 − 1.400 del bono = 5.600 en efectivo en la tienda.
    $recogido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $recogido, 2)->assertOk();
    $e->mover($e->dueno, $recogido, 4, ['pin' => PinDeEntrega::de($recogido)])->assertOk();

    // En efectivo por domiciliario: 3.500, el domicilio va con un crédito del bono.
    $efectivo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    entregarDelCierre($e, $efectivo);
    $pendiente = (float) DB::table('sales')->where('id', $efectivo)->value('total');
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/efectivo/'.Flota::domiId($e->domi).'/entregas', ['amount' => $pendiente])->assertCreated();

    // Con QR en la puerta: 7.000.
    $qr = cobradoConQrEnLaPuerta($e);

    return [$e, compact('recogido', 'efectivo', 'qr')];
}

it('el cierre cuenta pedido por pedido, la caja y lo que VeciPa\'Ya le liquida', function () {
    [$e, $ids] = diaConRecogidoEfectivoYQr();
    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();

    $pedidos = collect($c['pedidos'])->keyBy('order_id');
    expect($c['pedidos_entregados'])->toBe(3)
        ->and($pedidos[$ids['recogido']])->toMatchArray(['valor' => 7000, 'puso_vecipaya' => 1400, 'pagado' => 5600,
            'forma' => 'efectivo', 'recogido' => true])
        ->and($pedidos[$ids['efectivo']])->toMatchArray(['valor' => 3500, 'puso_vecipaya' => 0, 'pagado' => 3500,
            'forma' => 'efectivo', 'recogido' => false])
        ->and($pedidos[$ids['qr']])->toMatchArray(['valor' => 7000, 'pagado' => 7000, 'forma' => 'qr'])
        ->and((float) $c['ventas'])->toBe(17500.0)
        ->and((float) $c['bono_bienvenida'])->toBe(1400.0)
        ->and((float) $c['pagado_por_clientes'])->toBe(16100.0)
        ->and((float) $c['por_forma']['efectivo']['total'])->toBe(9100.0)
        ->and($c['por_forma']['efectivo']['pedidos'])->toBe([$ids['recogido'], $ids['efectivo']])
        ->and((float) $c['por_forma']['qr']['total'])->toBe(7000.0)
        // En la caja: lo recogido en la tienda y lo que entregó el domiciliario.
        ->and((float) $c['caja']['debes_tener'])->toBe(9100.0)
        ->and((float) $c['caja']['pendiente_domiciliarios'])->toBe(0.0)
        ->and((float) $c['fuera_de_caja'])->toBe(7000.0);

    $comision = round(17500 * (float) Ajustes::valor('operacion.comision_plataforma'), 2);
    expect((float) $c['comision'])->toBe($comision)
        ->and((float) $c['comision_porcentaje'])->toBe(round((float) Ajustes::valor('operacion.comision_plataforma') * 100, 2))
        ->and((float) $c['te_corresponde'])->toBe(17500 - $comision)
        ->and((float) $c['ya_en_efectivo'])->toBe(9100.0)
        ->and((float) $c['efectivo_con_domiciliarios'])->toBe(0.0)
        ->and((float) $c['te_liquida'])->toBe(round(17500 - $comision - 9100, 2));
});

it('el efectivo que el domiciliario aún no entrega sale aparte, sin cambiar lo que se liquida', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    entregarDelCierre($e, $id);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    expect((float) $c['efectivo_con_domiciliarios'])->toBe($total)
        ->and((float) $c['caja']['pendiente_domiciliarios'])->toBe($total)
        ->and((float) $c['ya_en_efectivo'])->toBe($total);

    $this->postJson('/v1/negocio/efectivo/'.Flota::domiId($e->domi).'/entregas', ['amount' => $total])->assertCreated();
    $d = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    expect((float) $d['efectivo_con_domiciliarios'])->toBe(0.0)
        ->and((float) $d['te_liquida'])->toBe((float) $c['te_liquida']);
});

it('el corte de la tienda descuenta el efectivo del pedido recogido y pagado en la tienda', function () {
    [$e] = diaConRecogidoEfectivoYQr();
    Sanctum::actingAs($e->dueno);
    $teLiquida = (float) $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json('te_liquida');

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');
    $corte = DB::table('settlements')->where('id', $liq)->first(['net_payable', 'carried_in']);

    // Antes solo restaba los 3.500 del domiciliario y le giraba otra vez los 5.600 que ya cobró ella.
    expect((float) $corte->carried_in)->toBe(-9100.0)
        ->and((float) $corte->net_payable)->toBe($teLiquida);
});

it('el domicilio pagado con QR no suma en el QR de la tienda y el cierre dice que es de VeciPa\'Ya', function () {
    // Como el pedido #80 de Mercadito Búho: el cliente pagó 1.500 de domicilio con el QR.
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => false, 'operacion.tarifa_domicilio' => 1500], null);
    $e = Pedidos::armar();
    $qr = cobradoConQrEnLaPuerta($e);
    expect(DB::table('sales')->where('id', $qr)->first(['delivery_fee', 'total']))
        ->toEqual((object) ['delivery_fee' => '1500.00', 'total' => '8500.00']);
    Sanctum::actingAs($e->dueno);

    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();

    expect(collect($c['pedidos'])->firstWhere('order_id', $qr))->toMatchArray(['pagado' => 7000, 'cobrado' => 8500])
        ->and((float) $c['por_forma']['qr']['total'])->toBe(7000.0)
        ->and((float) $c['por_forma']['qr']['cobrado'])->toBe(8500.0)
        ->and((float) $c['por_forma']['qr']['domicilios'])->toBe(1500.0)
        ->and((float) $c['fuera_de_caja'])->toBe(7000.0)
        ->and($c['domicilios_por_qr']['pedidos'])->toBe(1)
        ->and((float) $c['domicilios_por_qr']['total'])->toBe(1500.0)
        ->and($c['domicilios_por_qr']['texto'])
        ->toBe("Domicilios pagados con QR o en línea: son de VeciPa'Ya, por eso no suman en tu QR")
        // El domicilio del QR no es efectivo: no entra en los domicilios cobrados de la caja.
        ->and((float) $c['domicilios_cobrados']['total'])->toBe(0.0);
});
