<?php

use App\Models\User\UserAddress;
use App\Services\Avisos;
use App\Services\BoldService;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Se congela camino y tipo (null incluido), no el valor; regenerar con CONGELAR_FORMA=1.
function formaDe(mixed $valor, string $camino = ''): array
{
    if (is_array($valor) && $valor !== [] && array_is_list($valor)) {
        return formaDe($valor[0], $camino.'[]');
    }

    if (is_array($valor) && ! array_is_list($valor)) {
        $fuera = [];
        foreach ($valor as $clave => $dentro) {
            $fuera += formaDe($dentro, $camino === '' ? (string) $clave : $camino.'.'.$clave);
        }

        ksort($fuera);

        return $fuera;
    }

    return [$camino => get_debug_type($valor)];
}

// Tienda y dirección sin coordenadas y contactos con teléfono, como el escenario congelado.
function pedidoParaLaFormaV3(bool $conDomiciliario = true): array
{
    [$dueno, $negocio] = Tiendas::conDueno(['latitude' => null, 'longitude' => null]);
    $vecino = Personas::con(1);
    $vecino->forceFill(['phone' => '3001112233'])->save();
    $direccion = UserAddress::create([
        'user_id' => $vecino->getKey(), 'address' => 'Carrera 1 # 2-3', 'state' => 1,
    ]);
    $oferta = Surtido::oferta($negocio, 10000, 100);

    Sanctum::actingAs($vecino);
    $r = test()->postJson('/v1/orders/orders', [
        'user_id' => $vecino->getKey(), 'busines_id' => $negocio->id, 'address_id' => $direccion->id,
        'methods_id' => 1, 'products' => [Pedidos::unidades($oferta->product_id, 3)],
    ])->assertCreated();
    $id = (int) $r->json('order.order_id');

    if ($conDomiciliario) {
        $domi = Personas::con(3);
        $domi->forceFill(['phone' => '3004445566'])->save();
        DB::table('business_couriers')->insert([
            'business_id' => $negocio->id, 'courier_id' => Flota::domiId($domi), 'status' => 1,
        ]);
        DB::table('delivery_assignments')->insert([
            'sale_id' => $id, 'business_id' => $negocio->id, 'courier_id' => Flota::domiId($domi),
            // Antes de ahora: el cierre se guarda sin fracciones y el CHECK exige fin >= inicio.
            'assigned_at' => now()->subMinute(),
        ]);
    }

    return ['dueno' => $dueno, 'negocio' => $negocio, 'vecino' => $vecino, 'order_id' => $id, 'respuesta' => $r];
}

function formaCongelada(string $clave, array $viva, ?int $estado = null): array
{
    $ruta = __DIR__.'/forma-de-las-respuestas.json';

    $todo = is_file($ruta)
        ? (array) json_decode((string) file_get_contents($ruta), true)
        : [];

    if (env('CONGELAR_FORMA')) {
        $todo[$clave] = ['estado' => $estado, 'forma' => $viva];
        ksort($todo);
        file_put_contents(
            $ruta,
            json_encode($todo, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        return $viva;
    }

    // Sin forma congelada, comparar con [] daría un rojo que no explica nada.
    expect(array_key_exists($clave, $todo))->toBeTrue(
        "No hay forma congelada para «{$clave}». Si es nueva: CONGELAR_FORMA=1",
    );

    if ($estado !== null) {
        expect((int) ($todo[$clave]['estado'] ?? 0))->toBe($estado);
    }

    return (array) ($todo[$clave]['forma'] ?? []);
}

it('crear un pedido devuelve la forma congelada', function () {
    $viva = formaDe(pedidoParaLaFormaV3(false)['respuesta']->json());

    expect($viva)->toBe(formaCongelada('POST /v1/orders/orders', $viva, 201));
});

it('la lista del tendero devuelve la forma congelada', function () {
    // Con domiciliario: sin él la clave domiciliary sale null y la forma no cubre sus campos.
    $x = pedidoParaLaFormaV3();

    Sanctum::actingAs($x['dueno']);

    $r = test()->postJson('/v1/orders/business', [
        'business_id' => $x['negocio']->id,
    ])->assertOk();

    $viva = formaDe($r->json());

    expect($viva)->toBe(formaCongelada('POST /v1/orders/business', $viva, 200));
});

it('cancelar un pedido devuelve la forma congelada', function () {
    $x = pedidoParaLaFormaV3();

    $r = test()->putJson('/v1/orders/'.$x['order_id'].'/cancel', [
        'reason' => 'me equivoqué',
    ]);

    expect($r->status())->toBe(200, 'La cancelación no dio 200: '.$r->getContent());

    $viva = formaDe($r->json());

    expect($viva)->toBe(formaCongelada('PUT /v1/orders/{id}/cancel', $viva, 200));
});

it('el estado del pago devuelve la forma congelada', function () {
    // La app sondea esta ruta cada pocos segundos después de pagar.
    Bold::falso();
    $e = Pedidos::armar();
    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba', 'installments' => 1],
    ])->assertCreated()->json('order.order_id');

    $bold = Mockery::mock(BoldService::class);
    $bold->shouldReceive('checkPayment')->andReturn([
        'status' => 'PROCESSING',
        'transaction_id' => 'TX-QUE-NO-EXISTE-AUN',
    ]);
    app()->instance(BoldService::class, $bold);

    Sanctum::actingAs($e->vecino);

    $r = test()->getJson('/v1/payment/status?referenceId='.$pedido);
    expect($r->status())->toBe(200, 'El sondeo no dio 200: '.$r->getContent());

    $viva = formaDe($r->json());

    // La app lee estas tres: si una falta, el sondeo se queda esperando para siempre.
    expect($viva)->toHaveKeys(['payment_status', 'order_payment_state', 'status']);

    expect($viva)->toBe(formaCongelada('GET /v1/payment/status', $viva, 200));
});

it('los bancos de PSE devuelven la forma congelada', function () {
    // El banco 0 es el rótulo «seleccione su banco» de Bold y no se publica.
    $bold = Mockery::mock(BoldService::class);
    $bold->shouldReceive('bancosPse')->andReturn([
        'banks' => [
            ['bank_code' => 0, 'bank_name' => 'A continuacion seleccione su banco'],
            ['bank_code' => 1022, 'bank_name' => 'Banco Union'],
        ],
    ]);
    app()->instance(BoldService::class, $bold);

    Sanctum::actingAs(Personas::con(1));

    $r = test()->getJson('/v1/pse/bancos');
    expect($r->status())->toBe(200, $r->getContent());

    expect($r->json('data'))->toHaveCount(1);

    $viva = formaDe($r->json());
    expect($viva)->toBe(formaCongelada('GET /v1/pse/bancos', $viva, 200));
});

it('las tiendas para copiar devuelven la forma congelada', function () {
    [$dueno, $esquina] = Tiendas::conDueno(['name' => 'La Esquina']);
    $vecina = Tiendas::crear(['name' => 'La de Enfrente']);
    // Solo se copia entre negocios del mismo dueño y del mismo tipo.
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $vecina->getKey());
    Surtido::oferta($vecina, 5000, 3, producto: Surtido::producto(['name' => 'Arroz Diana']));

    Sanctum::actingAs($dueno);
    test()->withHeader('X-Negocio', (string) $esquina->id);

    $r = test()->getJson('/v1/negocio/productos/tiendas-para-copiar');
    expect($r->status())->toBe(200, $r->getContent());

    // Con la lista vacía, formaDe daría [] y no compararía ninguna clave.
    expect(collect($r->json('data'))->pluck('busines_id'))->toContain((int) $vecina->id);

    $viva = formaDe($r->json());
    expect($viva)->toBe(formaCongelada('GET /v1/negocio/productos/tiendas-para-copiar', $viva, 200));
});

it('marcar todos los avisos devuelve la forma congelada', function () {
    $u = Personas::con(1);
    Avisos::para($u->getKey(), 'pedido_en_camino', 'Tu pedido va en camino', push: false);

    Sanctum::actingAs($u);

    $r = test()->putJson('/v1/users/notifications/read-all');
    expect($r->status())->toBe(200, $r->getContent());

    expect($r->json('count'))->toBe(1);

    $viva = formaDe($r->json());
    expect($viva)->toBe(formaCongelada('PUT /v1/users/notifications/read-all', $viva, 200));
});

it('crear una resena devuelve la forma congelada', function () {
    $u = Personas::con(1);
    $u->forceFill(['phone' => '3001112233'])->save();
    $negocio = Tiendas::crear(['name' => 'La de la resena', 'latitude' => null, 'longitude' => null, 'type' => null]);

    Sanctum::actingAs($u);

    $r = test()->postJson('/v1/reviews/store', [
        'user_id' => $u->getKey(),
        'type' => 'business',
        'id' => $negocio->id,
        'qualification' => 5,
        'comment' => 'Llego rapido y bien empacado',
    ]);
    expect($r->status())->toBe(201, 'La resena no se creo: '.$r->getContent());

    $viva = formaDe($r->json());

    expect($viva)->toHaveKey('review.qualification');

    expect($viva)->toBe(formaCongelada('POST /v1/reviews/store', $viva, 201));
});

// Los cortes de la tienda, con una devolución en el corte para que la comisión devuelta valga algo.
it('los cortes de la tienda devuelven la forma congelada', function () {
    Bold::falso();
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 3);
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $corte = (int) test()->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');
    test()->putJson("/v1/admin/settlements/{$corte}", ['state' => 1])->assertOk();

    Sanctum::actingAs($e->dueno);
    $lista = formaDe(test()->getJson('/v1/negocio/cortes')->assertOk()->json());
    expect($lista)->toBe(formaCongelada('GET /v1/negocio/cortes', $lista, 200));
    $uno = formaDe(test()->getJson("/v1/negocio/cortes/{$corte}")->assertOk()->json());
    expect($uno)->toBe(formaCongelada('GET /v1/negocio/cortes/{id}', $uno, 200));
});

it('la forma congelada cubre los campos que mas duelen', function () {
    // Si una regeneración se tragara estos campos, las demás pruebas seguirían verdes.
    $ruta = __DIR__.'/forma-de-las-respuestas.json';
    $todo = (array) json_decode((string) file_get_contents($ruta), true);

    $faltan = [];

    $exigir = function (array $forma, array $campos, string $donde) use (&$faltan) {
        foreach ($campos as $campo) {
            if (! array_key_exists($campo, $forma)) {
                $faltan[] = $donde.' -> '.$campo;
            }
        }
    };

    $exigir((array) ($todo['POST /v1/orders/business']['forma'] ?? []), [
        'orders[].domiciliary.domiciliary_id',
        'orders[].delivery_address.address',
        'orders[].delivery_address.country',
        'orders[].details[].line_total',
        'orders[].details[].sale_unit',
        'orders[].cash_tendered',
        'orders[].change_due',
        'business.qualification',
    ], 'la lista del tendero');

    $exigir((array) ($todo['POST /v1/orders/orders']['forma'] ?? []), [
        'order.weighing_state',
        'order.promised_minutes',
        'order.business.logo',
        'order.details[].orderDet_id',
    ], 'crear un pedido');

    expect($faltan)->toBe([]);
});
