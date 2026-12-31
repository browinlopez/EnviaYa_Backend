<?php

declare(strict_types=1);

use App\Http\Controllers\Negocio\VentaDeMostradorController;
use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\CuentaDelNegocio;
use App\Services\Inventario\InventarioV3;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Ajustes::olvidar();
    Ajustes::guardar(['operacion.comision_plataforma' => 0.015, 'operacion.bono_bienvenida_activo' => false], null);
});

// El corte de hoy de la tienda, ya leído como lo ve el panel.
/** @return array<string, mixed> */
function corteDeLaTiendaHoy(Pedidos $e): array
{
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $id = (int) test()->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');

    return test()->getJson("/v1/admin/settlements/{$id}")->assertOk()->json();
}

/** @param array<string, mixed> $c */
function detalleCuadra(array $c): float
{
    return round(collect($c['items'])->sum(fn ($i) => (float) $i['net']) + (float) $c['carried_in']
        - (float) $c['counter_cash'] - (float) $c['cobrado_en_tienda'] + (float) $c['adjustments_total'], 2);
}

/** @return array<string, mixed> */
function cierreDeHoy(Pedidos $e): array
{
    Sanctum::actingAs($e->dueno);

    return test()->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
}

function ventaDeMostradorDelCierre(Pedidos $e, string $forma, int $cuantas = 1): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => $cuantas]], 'forma_de_pago' => $forma,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
}

it('el detalle del corte muestra el efectivo de los recogidos en su renglón y cuadra con el neto', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    $c = corteDeLaTiendaHoy($e);

    expect((float) $c['cobrado_en_tienda'])->toBe($total)
        ->and($c['cobrado_en_tienda_texto'])->toBe('Cobrado en la tienda (recogidos)')
        // Antes caía en el arrastre como si fuera saldo en rojo del corte anterior.
        ->and((float) $c['carried_in'])->toBe(0.0)
        ->and(detalleCuadra($c))->toBe((float) $c['net_payable']);
});

it('un corte de antes del #218, sin ese efectivo restado, sigue cuadrando y no inventa el renglón', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    $c = corteDeLaTiendaHoy($e);
    // Así quedaban: el neto con los $7.000 de más, como el corte #2 de Mercadito Búho.
    DB::table('settlements')->where('id', $c['id'])->update([
        'carried_in' => 0, 'net_payable' => DB::raw('net_payable + '.(float) $c['cobrado_en_tienda']),
    ]);

    $viejo = test()->getJson("/v1/admin/settlements/{$c['id']}")->assertOk()->json();

    expect((float) $viejo['cobrado_en_tienda'])->toBe(0.0)
        ->and(detalleCuadra($viejo))->toBe((float) $viejo['net_payable']);
});

it('con domicilio cobrado en efectivo, «te liquida» del Cierre es el neto del corte', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    $venta = DB::table('sales')->where('id', $id)->first(['total', 'delivery_fee']);
    // El domiciliario cobra el total con domicilio y se lo entrega a la tienda.
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/efectivo/'.Flota::domiId($e->domi).'/entregas', ['amount' => (float) $venta->total])
        ->assertCreated();

    $cierre = cierreDeHoy($e);
    $corte = corteDeLaTiendaHoy($e);

    expect((float) $venta->delivery_fee)->toBeGreaterThan(0.0)
        ->and((float) $cierre['por_forma']['efectivo']['total'])->toBe((float) $venta->total)
        ->and((float) $cierre['te_liquida'])->toBe((float) $corte['net_payable'])
        ->and(detalleCuadra($corte))->toBe((float) $corte['net_payable'])
        // El domicilio cobrado es de VeciPa'Ya: el Cierre dice cuánto y por qué baja el corte.
        ->and((float) $cierre['domicilios_cobrados']['total'])->toBe((float) $venta->delivery_fee)
        ->and($cierre['domicilios_cobrados']['pedidos'])->toBe(1);
});

// Por dentro del controlador: la puerta ya no deja abrir ventas así, pero las de antes existen.
/** @param list<array{0: int, 1: string}> $pagos monto y medio */
function ventaDeAntes(Pedidos $e, int $cuantas, array $pagos): int
{
    $c = app(VentaDeMostradorController::class);
    $privado = fn (string $m) => new ReflectionMethod($c, $m);
    [$lineas, $cifras] = $privado('armar')->invoke($c, (int) $e->negocio->id,
        [['products_id' => $e->arroz->product_id, 'amount' => $cuantas]]);
    $quien = (int) $e->dueno->getKey();

    return DB::transaction(function () use ($c, $privado, $e, $lineas, $cifras, $quien, $pagos) {
        /** @var OrdersSales $venta */
        $venta = $privado('abrirVenta')->invoke($c, (int) $e->negocio->id, $quien, $lineas, $cifras);
        $venta->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
        foreach (DB::table('sale_items')->where('sale_id', $venta->id)->pluck('id') as $linea) {
            app(InventarioV3::class)->venderEnMostrador((int) $linea, $quien);
        }
        foreach ($pagos as $i => [$monto, $medio]) {
            $pago = DB::table('payments')->insertGetId(['sale_id' => $venta->id, 'business_id' => $e->negocio->id,
                'payment_method_id' => $medio, 'amount' => $monto, 'currency' => $venta->currency, 'status' => 'succeeded',
                'paid_at' => now(), 'idempotency_key' => "antes:{$venta->id}:{$i}"]);
            if ($medio === 1) {
                DB::table('cash_register_movements')->insert(['cash_register_session_id' => $venta->cash_register_session_id,
                    'business_id' => $e->negocio->id, 'payment_id' => $pago, 'movement_type' => 'sale', 'amount_delta' => $monto,
                    'event_key' => "venta:{$venta->id}:{$i}", 'created_by' => $quien, 'created_at' => now()]);
            }
        }
        $venta->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        return (int) $venta->id;
    });
}

it('la transferencia vieja del mostrador va aparte del QR y se resta como plata que ya es de la tienda', function () {
    $e = Pedidos::armar();
    ventaDeAntes($e, 2, [[7000, 4]]);
    ventaDeMostradorDelCierre($e, 'efectivo');

    $c = cierreDeHoy($e);

    expect((float) $c['mostrador']['transferencia'])->toBe(7000.0)
        ->and((float) $c['mostrador']['qr'])->toBe(0.0)
        ->and((float) $c['mostrador']['efectivo'])->toBe(3500.0)
        ->and((float) $c['transferencia'])->toBe(7000.0)
        ->and(round((float) $c['te_corresponde'] - (float) $c['ya_en_efectivo'] - (float) $c['fiado']
            - (float) $c['transferencia'] - (float) $c['con_saldo'] + (float) $c['devoluciones']['saldo_generado'], 2))
        ->toBe((float) $c['te_liquida']);
});

it('Ingresos por medio de pago cuenta una sola vez la venta con dos pagos aprobados', function () {
    $e = Pedidos::armar();
    ventaDeAntes($e, 2, [[3000, 1], [4000, 5]]);
    ventaDeMostradorDelCierre($e, 'efectivo');
    Sanctum::actingAs($e->dueno);

    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk()->json();
    $medios = collect($ingresos['por_medio_hoy'])->pluck('total', 'medio')->map(fn ($t) => (float) $t)->all();

    // Antes la de dos pagos sumaba sus 7.000 dos veces: 3.000 + 4.000 no son dos ventas.
    expect($medios)->toEqual(['QR o transferencia en el mostrador' => 7000.0, 'Efectivo' => 3500.0])
        ->and(array_sum($medios))->toBe((float) $ingresos['hoy']);
});

it('el mostrador ya no acepta ventas nuevas por transferencia', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'transferencia',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()
        ->assertJsonPath('errors.forma_de_pago.0', 'En el mostrador se cobra en efectivo, con QR, con el datáfono o fiado.');
});

it('la comisión de Bold del QR del mostrador la paga VeciPa\'Ya: la tienda recibe lo cobrado menos el 1,5 %', function () {
    Bold::falso();
    $e = Pedidos::armar();
    $venta = ventaDeMostradorDelCierre($e, 'qr', 2);
    Bold::$estado = 'APPROVED';
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');
    $bold = (float) DB::table('payments')->where('sale_id', $venta)->where('status', 'succeeded')->value('gateway_fee');
    $comision = round(7000 * 0.015);

    $cierre = cierreDeHoy($e);
    $queda = app(CuentaDelNegocio::class)->entre((int) $e->negocio->id, now(), now());
    $corte = corteDeLaTiendaHoy($e);

    expect($bold)->toBeGreaterThan(0.0)
        ->and((float) DB::table('sales')->where('id', $venta)->value('platform_fee'))->toBe($comision)
        ->and((float) $corte['net_payable'])->toBe(7000 - $comision)
        ->and((float) $cierre['mostrador']['comision'])->toBe($comision)
        ->and((float) $cierre['comision'])->toBe($comision)
        ->and((float) $cierre['te_liquida'])->toBe(7000 - $comision)
        ->and((float) $queda['comision'])->toBe($comision);
});

it('los domicilios gratis del bono dicen que los paga VeciPa\'Ya y no tocan la caja', function () {
    $e = Pedidos::armar();

    expect(cierreDeHoy($e)['domicilios_gratis']['texto'])->toBe("Domicilios gratis: los paga VeciPa'Ya, no tocan tu caja");
});

it('cada pedido del corte dice su fecha, canal, entrega, medio de pago y comisión', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    $venta = DB::table('sales')->where('id', $id)->first(['platform_fee']);

    $renglon = collect(corteDeLaTiendaHoy($e)['items'])->firstWhere('order_id', $id);

    expect($renglon['canal'])->toBe('app')
        ->and($renglon['entrega'])->toBe('pickup')
        ->and($renglon['medio'])->toBe('Efectivo')
        ->and($renglon['comision'])->toEqual(round((float) $venta->platform_fee, 2))
        ->and($renglon['fecha'])->toStartWith(now()->toDateString());
});

it('cortes por hacer: la tienda que vendió hoy sale sin corte y deja de salir al generarlo', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    Sanctum::actingAs(Personas::con(4));
    $hoy = now('America/Bogota')->toDateString();

    $antes = test()->getJson('/v1/admin/settlements/sin-corte')->assertOk()->json();
    $tienda = collect($antes['negocios'])->firstWhere('business_id', $e->negocio->id);
    $dia = collect($antes['dias'])->firstWhere('fecha', $hoy);

    expect($tienda['dias'])->toEqual([['fecha' => $hoy, 'pedidos' => 1, 'vendido' => (float) DB::table('sales')->where('id', $id)->value('subtotal')]])
        ->and(collect($dia['sin_corte'])->pluck('business_id')->all())->toContain($e->negocio->id);

    corteDeLaTiendaHoy($e);
    Sanctum::actingAs(Personas::con(4));
    $despues = test()->getJson('/v1/admin/settlements/sin-corte')->assertOk()->json();

    expect(collect($despues['negocios'])->firstWhere('business_id', $e->negocio->id))->toBeNull()
        ->and(collect(collect($despues['dias'])->firstWhere('fecha', $hoy)['sin_corte'])->pluck('business_id')->all())
        ->not->toContain($e->negocio->id);
});
