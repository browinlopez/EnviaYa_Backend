<?php

declare(strict_types=1);

use App\Exceptions\FalloDeLaPasarela;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Si el pago no es tuyo, la V3 da 404 sin llamar a Bold: la referencia tiene que ser propia.
function referenciaPropiaConBold(int $estado, string $cuerpo): string
{
    Bold::falso();
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 4, 'payment_method' => ['bank_code' => 1007, 'bank_name' => 'Banco de prueba'],
        'payer' => ['document_type' => 'CEDULA', 'document_number' => '1047123456'],
    ])->assertCreated()->json('order.order_id');

    Http::swap(new Factory);
    Http::fake(['*' => Http::response($cuerpo, $estado)]);
    Sanctum::actingAs($e->vecino);

    return Bold::referencia($id);
}

it('una referencia que la pasarela no conoce da 404, no 500', function () {
    $ref = referenciaPropiaConBold(404, '{"payload": {"status_code": "PA_004", "message": "Reference Error"},'
        .' "errors": ["Reference NO-EXISTE not found"]}');

    $r = $this->getJson('/v1/bold/status/'.$ref);

    $r->assertStatus(404);
    expect($r->json('message'))->toBe('No encontramos ese pago.');
});

it('no filtra el cuerpo de la pasarela hacia el telefono', function () {
    $ref = referenciaPropiaConBold(404, '{"payload": {"status_code": "PA_004", "message": "Reference Error"},'
        .' "errors": ["Reference NO-EXISTE not found"]}');

    $crudo = $this->getJson('/v1/bold/status/'.$ref)->content();

    expect($crudo)
        ->not->toContain('PA_004')
        ->not->toContain('Reference Error')
        ->not->toContain('not found')
        ->not->toContain('payload');
});

it('un fallo de la pasarela sigue siendo 500, para que el telefono reintente', function () {
    $ref = referenciaPropiaConBold(503, '{"errors":["service unavailable"]}');

    $r = $this->getJson('/v1/bold/status/'.$ref);

    $r->assertStatus(500);
    expect($r->json('message'))->toContain('No pudimos consultar el pago');
    expect($r->content())->not->toContain('service unavailable');
});

it('la excepcion distingue el no-existe del resto mirando el estado, no el texto', function () {
    $noExiste = FalloDeLaPasarela::desde(
        new Illuminate\Http\Client\Response(
            new Response(404, [], '{"payload":{"status_code":"PA_004"}}')
        )
    );

    expect($noExiste->noExiste())->toBeTrue();
    expect($noExiste->estado())->toBe(404);
    expect($noExiste->codigo())->toBe('PA_004');

    $caida = FalloDeLaPasarela::desde(
        new Illuminate\Http\Client\Response(
            new Response(503, [], '{"errors":["nope"]}')
        )
    );

    expect($caida->noExiste())->toBeFalse();

    $conCodigo = FalloDeLaPasarela::desde(
        new Illuminate\Http\Client\Response(
            new Response(400, [], '{"errors":["MCFG_004 Not Available"]}')
        )
    );

    expect(str_contains($conCodigo->getMessage(), 'MCFG_004'))->toBeTrue();
    expect(str_contains($conCodigo->getMessage(), 'Not Available'))->toBeTrue();
});
