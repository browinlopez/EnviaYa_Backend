<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

it('devuelve una parte de una venta en efectivo: sale de la caja y vuelve al estante', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 3);
    $linea = Devoluciones::linea($venta);
    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(7.0)->and(Devoluciones::caja($venta))->toBe(10500.0);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()
        ->assertJsonPath('data.destino_por_defecto', 'efectivo')
        ->assertJsonPath('data.lineas.0.linea_id', $linea)
        ->assertJsonPath('data.lineas.0.devolvible', 3);

    $r = Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    expect($r->json('data.monto'))->toEqual(3500)
        ->and($r->json('data.destino'))->toBe('efectivo')
        ->and($r->json('data.como_va'))->toBe('devuelta_en_caja')
        ->and($r->json('data.estado'))->toBe('hecha')
        ->and($r->json('data.lineas.0.al_estante'))->toEqual(1)
        ->and((float) Surtido::saldo($e->arroz)->on_hand)->toBe(8.0)
        ->and(Devoluciones::caja($venta))->toBe(7000.0)
        ->and(DB::table('returns')->where('id', $r->json('data.devolucion_id'))->value('status'))->toBe('completed')
        ->and(DB::table('returns')->where('id', $r->json('data.devolucion_id'))->value('requested_by'))->toBe($e->dueno->getKey());

    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()
        ->assertJsonPath('data.lineas.0.devolvible', 2)->assertJsonPath('data.devuelto', 3500)
        ->assertJsonPath('data.devoluciones.0.como_va', 'devuelta_en_caja');
});

it('no deja devolver más de lo vendido, ni sumando devoluciones', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2);
    $linea = Devoluciones::linea($venta);
    $cuerpo = fn (int $n) => ['lineas' => [['linea_id' => $linea, 'cantidad' => $n]], 'motivo' => 'otro'];

    Devoluciones::devolver($e, 'ventas-mostrador', $venta, $cuerpo(3))->assertStatus(422)
        ->assertJsonPath('message', 'De «'.DB::table('sale_items')->where('id', $linea)->value('product_name').'» solo se pueden devolver 2.');
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, $cuerpo(2))->assertCreated();
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, $cuerpo(1))->assertStatus(422);

    expect(DB::table('returns')->where('sale_id', $venta)->count())->toBe(1)
        ->and(Devoluciones::caja($venta))->toBe(0.0);
});

it('lo dañado no vuelve al estante y la devolución con QR queda por transferencia', function () {
    Bold::falso();
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2, 'qr');
    Bold::avisar(Bold::referencia($venta))->assertOk();
    $linea = Devoluciones::linea($venta);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()
        ->assertJsonPath('data.destinos', ['efectivo', 'transferencia'])->assertJsonPath('data.destino_por_defecto', 'transferencia');

    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'danado', 'destino' => 'transferencia',
    ])->assertCreated()->assertJsonPath('data.como_va', 'por_transferir_tienda')->assertJsonPath('data.estado', 'plata_en_camino');

    // La caja no se toca: la transferencia la hace el tendero y la marca hecha en su panel.
    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(8.0)
        ->and(Devoluciones::caja($venta))->toBe(0.0)
        ->and(DB::table('payment_refunds')->where('return_id', DB::table('returns')->where('sale_id', $venta)->value('id'))->value('status'))
        ->toBe('pending');
});

it('una venta en efectivo del Mostrador no se devuelve por transferencia: sale de la caja', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2);
    $linea = Devoluciones::linea($venta);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()
        ->assertJsonPath('data.destinos', ['efectivo'])->assertJsonPath('data.destino_por_defecto', 'efectivo');

    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'transferencia',
    ])->assertStatus(422)->assertJsonPath('message', 'Pagó en efectivo: lo devuelto sale de la caja.');
    // El cambio por dañado tampoco la ofrece.
    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => $linea, 'cantidad' => 1, 'modo' => 'devolver', 'destino' => 'transferencia'])
        ->assertStatus(422);

    expect(DB::table('returns')->where('sale_id', $venta)->count())->toBe(0)->and(Devoluciones::caja($venta))->toBe(7000.0);
});
