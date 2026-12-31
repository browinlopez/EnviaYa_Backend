<?php

declare(strict_types=1);

use App\Services\Avisos;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Ventas\Pedidos;

function comoQuedo(int $pedido, string $tipo, $quien): ?string
{
    $f = DB::table('notifications')->where('user_id', $quien->getKey())->where('type', $tipo)->where('data->order_id', (string) $pedido)->first();
    expect($f)->not->toBeNull();

    return $f->attended_as;
}

function nuevoPedido(Pedidos $e, array $extra = []): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], $extra)->assertCreated()->json('order.order_id');
}

it('aceptar un pedido atiende su aviso y no el de otro', function () {
    $e = Pedidos::armar();
    $uno = nuevoPedido($e);
    $dos = nuevoPedido($e);
    expect(comoQuedo($uno, 'pedido_nuevo', $e->dueno))->toBeNull();

    $e->mover($e->dueno, $uno, 2)->assertOk();
    expect(comoQuedo($uno, 'pedido_nuevo', $e->dueno))->toBe('aceptado')
        ->and(comoQuedo($dos, 'pedido_nuevo', $e->dueno))->toBeNull()
        ->and(comoQuedo($uno, 'pedido_aceptado', $e->vecino))->toBeNull();

    Sanctum::actingAs($e->dueno);
    $avisos = collect($this->getJson('/v1/users/notifications')->assertOk()->json('notifications'));
    $fila = $avisos->first(fn ($a) => $a['tipo'] === 'pedido_nuevo' && (int) $a['datos']['order_id'] === $uno);
    expect($fila)->toMatchArray(['read' => true, 'atendido' => 'aceptado', 'atendido_texto' => 'Ya lo aceptaste']);
});

it('al cancelarlo lo anterior queda cancelado, y el aviso de la cancelación sigue pendiente', function () {
    $e = Pedidos::armar();
    $id = nuevoPedido($e);
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel", ['motivo' => 'Ya no lo quiero'])->assertOk();

    expect(comoQuedo($id, 'pedido_nuevo', $e->dueno))->toBe('cancelado')
        ->and(DB::table('notifications')->where('type', 'pedido_cancelado')->where('data->order_id', (string) $id)->whereNotNull('attended_at')->count())->toBe(0);
});

it('entregado atiende los pasos anteriores del cliente', function () {
    $e = Pedidos::armar();
    $id = nuevoPedido($e, ['pickup' => true, 'address_id' => null]);
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    expect(comoQuedo($id, 'pedido_aceptado', $e->vecino))->toBe('entregado')
        ->and(comoQuedo($id, 'pedido_entregado', $e->vecino))->toBeNull();
});

it('una visita que nadie contestó a tiempo sale como vencida', function () {
    $c = Conjunto::armar();
    $quien = $c->vecino('1', '101');
    $unidad = (int) DB::table('complex_unit_memberships')->where('user_id', $quien->getKey())->value('complex_unit_id');
    $base = ['complex_id' => DB::table('complex_units')->where('id', $unidad)->value('complex_id'), 'complex_unit_id' => $unidad, 'visitor_name' => 'Ana'];
    $vieja = (int) DB::table('complex_entry_requests')->insertGetId([...$base, 'expires_at' => now()->subMinute()]);
    $viva = (int) DB::table('complex_entry_requests')->insertGetId([...$base, 'expires_at' => now()->addMinutes(4)]);
    foreach ([$vieja, $viva] as $s) {
        Avisos::para($quien->getKey(), 'visita_por_autorizar', '¿La dejas entrar?', ['solicitud_id' => $s]);
    }

    Sanctum::actingAs($quien);
    $r = $this->getJson('/v1/users/notifications')->assertOk()->assertJsonPath('unread', 1);
    expect(collect($r->json('notifications'))->pluck('atendido', 'datos.solicitud_id')->all())->toEqual([$vieja => 'vencido', $viva => null]);
});
