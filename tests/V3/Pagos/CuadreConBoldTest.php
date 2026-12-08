<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// ADR-009 hecho 42: cada día se cuadra contra Bold; lo que no cuadra se ve, se avisa y se resuelve.
beforeEach(function () {
    Bold::falso();
    Carbon::setTestNow(now()->setTime(9, 0));
    config(['mail.default' => 'array', 'alertas.correo' => ['alertas@vecipaya.test']]);
});

afterEach(fn () => Carbon::setTestNow());

// Un pedido con QR que Bold confirma por el aviso: queda cobrado de los dos lados.
function cobradoEnElCuadre(): array
{
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($venta))->assertOk();

    return [$venta, Bold::referencia($venta)];
}

// Un QR que se venció aquí y Bold sí cobró, sin que llegara el aviso.
function vencidoQueBoldCobro(): array
{
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');
    $referencia = Bold::referencia($venta);
    Bold::$porReferencia[$referencia] = ['status' => 'EXPIRED'];
    Carbon::setTestNow(now()->addMinutes(61));
    test()->artisan('pagos:vencer-cobros')->assertSuccessful();
    Bold::$porReferencia[$referencia] = ['status' => 'APPROVED'];
    Bold::$estado = 'APPROVED';

    return [$venta, $referencia];
}

function cuadrarHoy(): void
{
    test()->artisan('pagos:cuadrar-bold', ['--fecha' => now()->toDateString()])->assertSuccessful();
}

/** @return array<string, string> referencia => kind */
function renglonesDelCuadre(): array
{
    return DB::table('reconciliation_items')->pluck('kind', 'external_reference')->all();
}

function correosEnviados(): int
{
    return app('mailer')->getSymfonyTransport()->messages()->count();
}

it('un día que cuadra queda cerrado y no manda correo', function () {
    [, $ref] = cobradoEnElCuadre();

    cuadrarHoy();

    expect(renglonesDelCuadre())->toBe([$ref => 'matched'])
        ->and(DB::table('reconciliations')->sole())->toMatchObject(['provider' => 'bold', 'status' => 'closed'])
        ->and(correosEnviados())->toBe(0);
});

it('encuentra lo que falta en Bold, lo que falta aquí y el monto distinto, y avisa por correo', function () {
    [, $cuadra] = cobradoEnElCuadre();
    [, $soloAqui] = cobradoEnElCuadre();
    [, $otroMonto] = cobradoEnElCuadre();
    [$venta, $soloEnBold] = vencidoQueBoldCobro();
    Bold::$porReferencia[$soloAqui] = ['status' => 'REJECTED'];
    Bold::$porReferencia[$otroMonto] = ['status' => 'APPROVED', 'monto' => 1.0];

    cuadrarHoy();

    expect(renglonesDelCuadre())->toEqual([
        $cuadra => 'matched', $soloAqui => 'missing_in_provider', $otroMonto => 'amount_mismatch', $soloEnBold => 'missing_in_ours',
    ])->and(DB::table('reconciliations')->value('status'))->toBe('review')->and(correosEnviados())->toBe(1);

    // Lo cobrado en Bold que aquí no quedó sale en «Cobros sin pedido» para devolverlo o asignarlo.
    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/payments?status_group=sin_capturar')->assertOk()->assertJsonPath('data.0.orderSales_id', $venta);
});

it('repetir el cuadre del día no duplica renglones y conserva lo resuelto', function () {
    [, $soloAqui] = cobradoEnElCuadre();
    Bold::$porReferencia[$soloAqui] = ['status' => 'REJECTED'];
    cuadrarHoy();
    Sanctum::actingAs(Personas::con(4));
    $renglon = (int) DB::table('reconciliation_items')->value('id');
    $this->postJson("/v1/admin/payments/cuadres/renglones/{$renglon}/resolver", ['nota' => 'Bold lo corrigió a mano'])->assertOk();

    cuadrarHoy();

    expect(DB::table('reconciliation_items')->count())->toBe(1)
        ->and(DB::table('reconciliation_items')->value('resolution_note'))->toBe('Bold lo corrigió a mano')
        ->and(DB::table('reconciliations')->count())->toBe(1)
        ->and(DB::table('reconciliations')->value('status'))->toBe('closed');
});

it('el panel lista los días, muestra las diferencias y resolver el cobro sin pedido cierra el día', function () {
    [, $soloEnBold] = vencidoQueBoldCobro();
    cuadrarHoy();
    Sanctum::actingAs(Personas::con(4));

    $dia = $this->getJson('/v1/admin/payments/cuadres')->assertOk()->json('data.0');
    expect($dia)->toMatchArray(['status' => 'review', 'pendientes' => 1, 'diferencias' => 1]);
    $detalle = $this->getJson("/v1/admin/payments/cuadres/{$dia['id']}")->assertOk();
    $renglon = $detalle->json('data.0');
    expect($renglon)->toMatchArray(['external_reference' => $soloEnBold, 'kind' => 'missing_in_ours', 'cobro_sin_pedido' => true]);

    $this->postJson("/v1/admin/payments/{$renglon['payment_id']}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])->assertOk();

    expect($this->getJson("/v1/admin/payments/cuadres/{$dia['id']}")->json('cuadre'))
        ->toMatchArray(['status' => 'closed', 'pendientes' => 0])
        ->and(DB::table('reconciliation_items')->value('resolution_note'))->toContain('devuelto por fuera');
});

it('si Bold no contesta queda anotado sin darlo por cuadrado', function () {
    [, $ref] = cobradoEnElCuadre();
    Bold::$porReferencia[$ref] = ['status' => 'caida'];

    cuadrarHoy();

    expect(renglonesDelCuadre())->toBe([$ref => 'provider_error'])
        ->and(DB::table('reconciliation_items')->value('status'))->toBe('unmatched')
        ->and(DB::table('reconciliations')->value('status'))->toBe('review');
});

it('ver el cuadre pide el módulo de pagos y volver a cuadrar pide gestionar', function () {
    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_CONSULTA]));
    $this->getJson('/v1/admin/payments/cuadres')->assertOk()->assertJsonPath('data', []);
    $this->postJson('/v1/admin/payments/cuadres/correr', ['fecha' => now()->subDay()->toDateString()])->assertForbidden();

    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/payments/cuadres/correr', ['fecha' => now()->toDateString()])->assertStatus(422);
    $this->postJson('/v1/admin/payments/cuadres/correr', ['fecha' => now()->subDay()->toDateString()])->assertOk()
        ->assertJsonPath('diferencias', 0);
});
