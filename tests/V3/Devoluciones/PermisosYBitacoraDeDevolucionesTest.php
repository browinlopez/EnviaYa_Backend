<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

/** @param list<string> $permisos */
function administradorQueDevuelve(Pedidos $e, array $permisos): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Devoluciones', 'email' => 'devol-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    test()->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => $permisos])->assertOk();

    return User::findOrFail($id);
}

it('devolver en el Mostrador pide «mostrador» y en un pedido «pedidos»', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2);
    $pedido = Devoluciones::pedidoEntregado($e, 2);
    $soloPedidos = administradorQueDevuelve($e, ['pedidos']);
    $cuerpo = fn (int $v) => ['lineas' => [['linea_id' => Devoluciones::linea($v), 'cantidad' => 1]], 'motivo' => 'otro'];

    Sanctum::actingAs($soloPedidos);
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", $cuerpo($venta))->assertForbidden()
        ->assertJsonPath('permiso', 'mostrador');
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/cambio", ['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1, 'modo' => 'mismo'])
        ->assertForbidden();
    $this->postJson("/v1/negocio/pedidos/{$pedido}/devolucion", $cuerpo($pedido))->assertCreated();

    $soloMostrador = administradorQueDevuelve($e, ['mostrador']);
    Sanctum::actingAs($soloMostrador);
    $this->getJson("/v1/negocio/pedidos/{$pedido}/devolvible")->assertForbidden()->assertJsonPath('permiso', 'pedidos');
    $this->getJson("/v1/negocio/clientes/{$e->vecino->getKey()}/saldo-a-favor")->assertForbidden();
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", $cuerpo($venta))->assertCreated();
});

it('toda devolución y todo cambio quedan en la bitácora con quién los hizo', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 3);
    $linea = Devoluciones::linea($venta);
    $admin = administradorQueDevuelve($e, ['mostrador']);

    Sanctum::actingAs($admin);
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => $linea, 'cantidad' => 1, 'modo' => 'mismo'])->assertCreated();

    $bitacora = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->orderBy('id')->get(['user_id', 'action', 'detail']);
    $devolucion = $bitacora->firstWhere('action', 'venta_devuelta');
    $cambio = $bitacora->firstWhere('action', 'cambio_danado');

    expect($devolucion->user_id)->toBe($admin->getKey())
        ->and($cambio->user_id)->toBe($e->dueno->getKey())
        ->and(json_decode((string) $cambio->detail, true))->toMatchArray(['venta' => $venta, 'modo' => 'mismo'])
        ->and(DB::table('returns')->where('sale_id', $venta)->value('requested_by'))->toBe($admin->getKey())
        ->and(DB::table('sale_exchanges')->where('sale_id', $venta)->value('created_by'))->toBe($e->dueno->getKey());

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/equipo/bitacora?user_id={$admin->getKey()}")->assertOk()
        ->assertJsonPath('data.0.label', 'Devolvió productos de una venta del Mostrador');
});
