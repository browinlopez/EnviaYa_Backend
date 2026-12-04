<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

/** @return array<string, mixed> */
function direccionQueVaABold(Pedidos $e): array
{
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba', 'installments' => 1],
    ])->assertCreated();

    $enviadas = collect(Http::recorded())->map(fn ($par) => $par[0]);
    $intento = $enviadas->first(fn (Request $r) => str_ends_with($r->url(), '/v1/payment-intent'));
    $cobro = $enviadas->first(fn (Request $r) => str_ends_with($r->url(), '/v1/payment'));

    // El intento y el cobro llevan la misma dirección: Bold valida las dos.
    expect($cobro->data()['payer']['billing_address'])->toBe($intento->data()['customer']['billing_address']);

    return $intento->data()['customer']['billing_address'];
}

it('manda la ciudad y el departamento de la dirección como texto', function () {
    $e = Pedidos::armar();
    $muni = DB::table('municipalities')->join('departments', 'departments.id', '=', 'municipalities.department_id')
        ->where('municipalities.name', 'Barranquilla')->first(['municipalities.id', 'departments.name as depto']);
    $e->direccion->update(['municipality_id' => $muni->id]);

    $direccion = direccionQueVaABold($e);

    expect($direccion['province'])->toBe($muni->depto)->toBeString()
        ->and($direccion['city'])->toBe('Barranquilla')
        ->and($direccion['country'])->toBe('CO');
});

it('sin municipio en la dirección el departamento va nulo, que Bold acepta', function () {
    $e = Pedidos::armar();

    expect(direccionQueVaABold($e)['province'])->toBeNull();
});
