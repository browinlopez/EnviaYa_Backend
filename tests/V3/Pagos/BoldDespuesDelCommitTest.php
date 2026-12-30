<?php

declare(strict_types=1);

use App\Models\Payment\PaymentIntent;
use App\Services\ConfirmacionDePago;
use App\Services\PreordenesVencidas;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Bold se llama con la venta, el intento, la transacción y el pago ya confirmados en la base.

/** @param list<array<string, mixed>> $vistos */
function boldQueMiraLaBase(array &$vistos, bool &$cobroCaido = false): void
{
    config([
        'services.bold.base_url' => 'https://bold.prueba',
        'services.bold.webhook_secret' => Bold::SECRETO,
        'services.bold.entorno' => 'produccion',
    ]);

    Http::fake(function (Request $r) use (&$vistos, &$cobroCaido) {
        $ruta = (string) parse_url($r->url(), PHP_URL_PATH);
        $referencia = (string) ($r->data()['reference_id'] ?? '');
        $intento = DB::table('payment_intents')->where('provider_reference', $referencia)->first();
        $vistos[] = [
            'ruta' => $ruta,
            'nivel' => DB::transactionLevel(),
            'pago_pendiente' => $intento !== null
                && DB::table('payments')->where('payment_intent_id', $intento->id)->where('status', 'pending')->exists()
                && DB::table('payment_transactions')->where('payment_intent_id', $intento->id)->exists()
                && DB::table('sales')->where('id', $intento->sale_id)->exists(),
        ];

        return match (true) {
            $ruta === '/v1/payment-intent' => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
            $cobroCaido => Http::response(['errors' => ['caída']], 500),
            default => Http::response(['payload' => [
                'transaction_id' => 'TX-'.$referencia, 'status' => 'PROCESSING',
                'next_actions' => ['qr_payload' => 'QR-'.$referencia, 'expires_in' => 600],
            ]]),
        };
    });
}

it('el pedido con pasarela llama a Bold con todo confirmado y fuera de la transacción', function () {
    $vistos = [];
    boldQueMiraLaBase($vistos);
    $e = Pedidos::armar();
    // DatabaseTransactions envuelve la prueba: ese es el nivel «sin transacción propia».
    $base = DB::transactionLevel();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->assertJsonPath('action.qr_payload', fn ($qr) => str_starts_with((string) $qr, 'QR-ORD-'))
        ->json('order.order_id');

    expect(array_column($vistos, 'ruta'))->toBe(['/v1/payment-intent', '/v1/payment'])
        ->and(array_unique(array_column($vistos, 'nivel')))->toBe([$base])
        ->and(array_unique(array_column($vistos, 'pago_pendiente')))->toBe([true])
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->value('status'))->toBe('active')
        ->and(DB::table('payment_transactions')->where('sale_id', $id)->value('provider_transaction_id'))->toStartWith('TX-ORD-');
});

it('si Bold falla al cobrar, el pago queda fallido, se suelta lo apartado y la venta sigue escondida', function () {
    $vistos = [];
    $caido = true;
    boldQueMiraLaBase($vistos, $caido);
    $e = Pedidos::armar();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])->assertStatus(422)
        ->assertJsonPath('message', 'No pudimos iniciar el cobro, así que no creamos el pedido. Inténtalo de nuevo o elige pago en efectivo.');

    $venta = DB::table('sales')->where('business_id', $e->negocio->id)->sole();
    expect($venta->status)->toBe('draft')
        ->and(DB::table('payments')->where('sale_id', $venta->id)->value('status'))->toBe('failed')
        ->and(DB::table('payment_transactions')->where('sale_id', $venta->id)->value('status'))->toBe('failed')
        ->and(DB::table('payment_intents')->where('sale_id', $venta->id)->value('status'))->toBe('failed')
        ->and(DB::table('inventory_reservations')->where('sale_id', $venta->id)->where('status', 'active')->count())->toBe(0)
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);

    // Un reintento funciona: nada quedó apartado por el intento caído.
    $caido = false;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])->assertCreated();
    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);
});

it('repetir el pedido con la misma Idempotency-Key devuelve el mismo pedido y no vuelve a llamar a Bold', function () {
    $vistos = [];
    boldQueMiraLaBase($vistos);
    $e = Pedidos::armar();
    $clave = ['Idempotency-Key' => (string) Str::uuid()];

    $primera = $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5], $clave)->assertCreated();
    $segunda = $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5], $clave)->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($segunda->json())->toBe($primera->json())
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1)
        ->and($vistos)->toHaveCount(2);
});

it('el QR del mostrador también llama a Bold con el intento ya confirmado', function () {
    $vistos = [];
    boldQueMiraLaBase($vistos);
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $base = DB::transactionLevel();

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]], 'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect(array_unique(array_column($vistos, 'nivel')))->toBe([$base])
        ->and(array_unique(array_column($vistos, 'pago_pendiente')))->toBe([true]);
});

it('si Bold falla al cobrar una preorden del chat, se puede volver a pagar', function () {
    $vistos = [];
    $caido = true;
    boldQueMiraLaBase($vistos, $caido);
    $e = Pedidos::armar();
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000001, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    $pagar = fn () => $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'methods_id' => 5,
    ]);

    $pagar()->assertStatus(422);
    $caido = false;
    $id = (int) $pagar()->assertCreated()->json('order.order_id');

    expect(DB::table('preorders')->where('message_id', $mensaje)->value('sale_id'))->toBe($id);

    // El QR sin pagar se reemplaza: el intento anterior queda anulado, nunca dos vivos.
    $otro = (int) $pagar()->assertCreated()->json('order.order_id');
    expect($otro)->not->toBe($id)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled');

    // Ya cobrado, no se paga dos veces.
    $intento = PaymentIntent::where('sale_id', $otro)->firstOrFail();
    app(ConfirmacionDePago::class)->aplicar($intento, [
        'status' => 'APPROVED', 'transaction_id' => 'TX-'.$intento->provider_reference,
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP (Colombian Pesos)'],
    ]);
    $pagar()->assertStatus(409)->assertJsonPath('reason', 'preorden_pagada');
});

it('si Bold falla al cobrar, el cupón vuelve: el reintento lo puede usar', function () {
    $vistos = [];
    $caido = true;
    boldQueMiraLaBase($vistos, $caido);
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/marketing/coupons', [
        'code' => 'UNAVEZ', 'type' => 'percent', 'value' => 10, 'max_uses' => 1, 'max_uses_per_user' => 1,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];

    $e->pedir($lineas, ['methods_id' => 5, 'coupon_code' => 'UNAVEZ'])->assertStatus(422);

    $caido = false;
    $id = (int) $e->pedir($lineas, ['methods_id' => 5, 'coupon_code' => 'UNAVEZ'])->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $id)->value('discount'))->toBe(700.0);
});

it('la preorden con el QR sin cobrar sigue en «por pagar» del comprador', function () {
    $vistos = [];
    $caido = false;
    boldQueMiraLaBase($vistos, $caido);
    $e = Pedidos::armar();
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000002, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 1, 'price' => 3500]],
        'total' => 3500,
    ];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['preorder_message_id' => $mensaje, 'methods_id' => 5])
        ->assertCreated();

    Sanctum::actingAs($e->vecino);
    $pendientes = $this->getJson('/v1/preordenes/pendientes')->assertOk()->json('data');
    expect(collect($pendientes)->pluck('que')->all())->toContain('por_pagar');
});

// Decisión del dueño: «Pagado» solo con la plata; un QR rechazado vuelve a por pagar y vence.
it('la preorden pagada con QR espera a Bold: rechazada vuelve a por pagar y vence; cobrada queda pagada', function () {
    $vistos = [];
    $caido = false;
    boldQueMiraLaBase($vistos, $caido);
    $e = Pedidos::armar();
    $armar = function (int $id) use ($e) {
        $tarjeta = [
            'type' => 'preorder', 'preorder_id' => $id, 'de' => 'cliente', 'status' => 'pending',
            'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
            'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 1, 'price' => 3500]],
            'total' => 3500,
        ];
        Sanctum::actingAs($e->vecino);
        $mensaje = (int) $this->postJson('/v1/chats/send-message', [
            'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
            'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
        ])->assertCreated()->json('data.message_id');
        Sanctum::actingAs($e->dueno);
        $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
            ->assertOk();
        Sanctum::actingAs($e->vecino);

        return $mensaje;
    };
    $carta = fn (int $m) => json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);
    $pagar = fn (int $m) => (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'preorder_message_id' => $m, 'methods_id' => 5,
    ])->assertCreated()->json('order.order_id');

    $rechazada = $armar(1733100000021);
    $venta = $pagar($rechazada);
    expect($carta($rechazada))->toMatchArray(['status' => 'confirmed', 'cobro_en_curso' => true, 'order_id' => $venta]);

    $intento = PaymentIntent::where('sale_id', $venta)->firstOrFail();
    app(ConfirmacionDePago::class)->aplicar($intento, ['status' => 'REJECTED', 'transaction_id' => 'TX-R'.$intento->provider_reference]);
    expect($carta($rechazada)['status'])->toBe('confirmed')->and($carta($rechazada))->not->toHaveKey('cobro_en_curso');

    $cobrada = $armar(1733100000022);
    $otra = $pagar($cobrada);
    $intento = PaymentIntent::where('sale_id', $otra)->firstOrFail();
    app(ConfirmacionDePago::class)->aplicar($intento, [
        'status' => 'APPROVED', 'transaction_id' => 'TX-'.$intento->provider_reference,
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP (Colombian Pesos)'],
    ]);
    expect($carta($cobrada))->toMatchArray(['status' => 'paid', 'order_id' => $otra]);

    // Pasada la hora se anula solo la que no se cobró; la pagada no se toca.
    $this->travel(61)->minutes();
    expect(app(PreordenesVencidas::class)->barrer())->toBe(1)
        ->and($carta($rechazada))->toMatchArray(['status' => 'cancelled', 'cancelada_por' => 'vencida'])
        ->and(DB::table('sales')->where('id', $venta)->value('status'))->toBe('cancelled')
        ->and($carta($cobrada)['status'])->toBe('paid');
});
