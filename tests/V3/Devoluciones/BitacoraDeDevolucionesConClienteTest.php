<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\User;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// La bitácora cuenta si una devolución se rebajó del fiado y a quién, solo con el nombre de Fiado.

function fiadoParaLaBitacora(Pedidos $e): void
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
}

function pedidoAFiadoEntregado(Pedidos $e, int $arroces, bool $comoDelMostrador): int
{
    fiadoParaLaBitacora($e);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $arroces)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');

    if ($comoDelMostrador) {
        // El Mostrador no fía, pero hay ventas así en la base: un fiado puesto como del Mostrador.
        $turno = DB::table('sales')->where('id', Devoluciones::delMostrador($e, 1))->value('cash_register_session_id');
        DB::table('sales')->where('id', $id)->update([
            'channel' => 'pos', 'cash_register_session_id' => $turno, 'created_by' => $e->dueno->getKey(),
        ]);
    }
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    return $id;
}

function administradoraDeLaBitacora(Pedidos $e): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Bitácora', 'email' => 'bitacora-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    test()->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => ['mostrador', 'pedidos']])->assertOk();

    return User::findOrFail($id);
}

/** @return array<string, mixed> */
function detalleDeLaBitacora(Pedidos $e, string $accion): array
{
    $fila = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->where('action', $accion)
        ->orderByDesc('id')->value('detail');

    return json_decode((string) $fila, true) ?? [];
}

it('la devolución del Mostrador a fiado que hace el dueño dice fiado y el nombre del cliente', function () {
    $e = Pedidos::armar();
    $venta = pedidoAFiadoEntregado($e, 2, true);

    $r = Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->assertJsonPath('data.como_va', 'rebajada_del_fiado');

    expect(detalleDeLaBitacora($e, 'venta_devuelta'))->toMatchArray([
        'venta' => $venta, 'devolucion' => $r->json('data.devolucion_id'), 'monto' => 3500,
        'destino' => 'fiado', 'cliente' => $e->vecino->name,
    ]);
});

it('la de una administradora también dice fiado, el cliente y el monto', function () {
    $e = Pedidos::armar();
    $venta = pedidoAFiadoEntregado($e, 2, true);
    $admin = administradoraDeLaBitacora($e);

    Sanctum::actingAs($admin);
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $fila = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->where('action', 'venta_devuelta')->first();
    expect($fila->user_id)->toBe($admin->getKey())
        ->and(json_decode((string) $fila->detail, true))->toMatchArray([
            'venta' => $venta, 'monto' => 3500, 'destino' => 'fiado', 'cliente' => $e->vecino->name, 'motivo' => 'no_lo_quiere',
        ]);
});

it('un pedido pagado con fiado que se devuelve también queda como fiado', function () {
    $e = Pedidos::armar();
    $pedido = pedidoAFiadoEntregado($e, 2, false);

    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->assertJsonPath('data.como_va', 'rebajada_del_fiado');

    expect(detalleDeLaBitacora($e, 'pedido_devolucion'))->toMatchArray(['destino' => 'fiado', 'cliente' => $e->vecino->name]);
});

it('sin fiado se deja el destino de siempre y se suma el cliente, sin datos de más', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 2);

    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'saldo',
    ])->assertCreated();

    $detalle = detalleDeLaBitacora($e, 'pedido_devolucion');
    expect($detalle)->toMatchArray(['destino' => 'saldo', 'cliente' => $e->vecino->name])
        ->and(array_keys($detalle))->each->toBeIn(['venta', 'devolucion', 'monto', 'destino', 'cliente']);
});

it('una venta del Mostrador sin cliente no inventa un nombre', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2);

    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    expect(detalleDeLaBitacora($e, 'venta_devuelta'))->toMatchArray(['destino' => 'efectivo'])->not->toHaveKey('cliente');
});
