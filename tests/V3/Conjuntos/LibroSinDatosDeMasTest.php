<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function visitaDeMarta(Conjunto $c): int
{
    $c->enTurno();

    return (int) test()->postJson('/v1/conjunto/porteria/visitantes', [
        'kind' => 'visitante', 'visitor_name' => 'Marta Robles', 'visitor_document' => '1098765678',
        'visitor_phone' => '3001234321', 'tower' => 'Torre 2', 'apartment' => '201',
    ])->assertCreated()->json('entry_id');
}

it('el celador ve cédula y teléfono con los cuatro últimos, también en «adentro»; el administrador, completos', function () {
    $c = Conjunto::armar();
    visitaDeMarta($c);

    $fila = $this->getJson('/v1/conjunto/porteria/entradas')->assertOk()->json('data.0');
    expect($fila['visitor_document'])->toBe('••••5678')->and($fila['visitor_phone'])->toBe('••••4321')
        ->and($fila['visitor_name'])->toBe('Marta Robles')
        ->and(collect($this->getJson('/v1/conjunto/porteria/adentro')->assertOk()->json('data'))->pluck('documento')->all())
        ->each->toStartWith('••••');

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/porteria/entradas')->assertOk()
        ->assertJsonPath('data.0.visitor_document', '1098765678')->assertJsonPath('data.0.visitor_phone', '3001234321');
});

it('buscar % o _ en el libro no lo devuelve todo; por nombre sí encuentra', function () {
    $c = Conjunto::armar();
    visitaDeMarta($c);

    expect($this->getJson('/v1/conjunto/porteria/entradas?search=Marta')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/v1/conjunto/porteria/entradas?search=%25')->json('data'))->toHaveCount(0)
        ->and($this->getJson('/v1/conjunto/porteria/entradas?search=M_rta')->json('data'))->toHaveCount(0);
    $this->getJson('/v1/conjunto/porteria/entradas?search='.urlencode('\\'))->assertOk();
});

it('marcar la salida queda en la auditoría con quién y cuándo', function () {
    $c = Conjunto::armar();
    $id = visitaDeMarta($c);
    // El paquete no audita en consola y las pruebas corren en consola.
    config(['audit.console' => true]);

    $this->putJson("/v1/conjunto/porteria/entradas/{$id}/salida")->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/audits?page=1&event=updated&days=1')->assertOk()->json('data'))
        ->first(fn ($a) => (int) $a['auditable_id'] === $id && str_contains((string) $a['auditable_type'], 'Entr'));

    expect($fila)->not->toBeNull()
        ->and($fila['new_values'])->toContain('exited_at')
        ->and((int) DB::table('complex_entries')->where('id', $id)->value('exit_registered_by'))->toBe($c->celador->getKey());
});

it('la portería no ve el total ni los precios del pedido, ni al verificar ni en el libro', function () {
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '4', '402');
    $pedido = Flota::despachado($e);
    Sanctum::actingAs($e->domi);
    $codigo = $this->postJson('/v1/domiciliaries/access-code')->json('code');
    $total = (string) DB::table('sales')->where('id', $pedido)->value('total');

    $c->enTurno();
    $verificado = $this->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo])->assertOk();
    expect($verificado->json('orders.0'))->toHaveKeys(['orderSales_id', 'tower', 'apartment'])
        ->not->toHaveKey('total')
        ->and($verificado->json('orders.0.items.0'))->not->toHaveKey('price')->not->toHaveKey('unit_price')
        ->and($verificado->getContent())->not->toContain($total);

    foreach ([$c->celador, $c->dueno] as $quien) {
        Sanctum::actingAs($quien);
        $libro = $this->getJson('/v1/conjunto/porteria/entradas')->assertOk();
        expect($libro->json('data.0.orders.0'))->not->toHaveKey('total')->not->toHaveKey('subtotal')
            ->and($libro->getContent())->not->toContain($total);
    }
});
