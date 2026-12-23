<?php

declare(strict_types=1);

use App\Models\Promotion;
use App\Services\PreordenDelChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

it('la promoción de porcentaje rebaja sobre el precio al 100 y nunca pasa del porcentaje', function () {
    $promo = new Promotion(['tipo' => Promotion::PORCENTAJE, 'percentage_discount' => 0.10]);
    $dieciseis = new Promotion(['tipo' => Promotion::PORCENTAJE, 'percentage_discount' => 0.16]);

    // $1.050 se cobra $1.100; al 10 % queda en $1.000 y no en $900.
    expect($promo->descuentoSobre(1, 1050))->toBe(100.0)
        ->and($promo->descuentoSobre(3, 1050))->toBe(300.0)
        ->and($promo->descuentoSobre(1, 3500))->toBe(300.0)
        // $1.000 al 16 % no se cobra $800 (20 %): sube a $900.
        ->and($dieciseis->descuentoSobre(1, 1000))->toBe(100.0)
        ->and((new Promotion(['tipo' => Promotion::PORCENTAJE, 'percentage_discount' => 0.20]))->descuentoSobre(2, 3500))
        ->toBe(1400.0);
});

it('la promoción de porcentaje cobra lo mismo en el mostrador', function () {
    $e = Pedidos::armar();
    DB::table('business_products')->where('id', $e->arroz->id)->update(['price' => 1050]);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', [
        'texto' => '10% en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 10, 'hasta' => 'semana',
    ])->assertCreated();

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]],
    ])->assertOk()->assertJsonPath('data.subtotal', 1100)->assertJsonPath('data.total', 1000);
});

it('en el mostrador un precio a mano por debajo de $100 se rechaza con un mensaje claro', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1, 'price' => 40]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()
        ->assertJsonPath('message', 'El precio por unidad debe ser de al menos $100.');

    // Ni una venta completada en $0 sin pago.
    expect(DB::table('sales')->where('business_id', $e->negocio->id)->where('channel', 'pos')->count())->toBe(0);
});

it('el ajuste de la preorden no acepta un precio a mano por debajo de $100', function () {
    $e = Pedidos::armar();
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000900, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]]];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed',
        'items' => [[...$tarjeta['items'][0], 'price' => 40]]]])
        ->assertUnprocessable()->assertJsonPath('reason', 'precio_invalido')
        ->assertJsonPath('message', 'El precio por unidad debe ser de al menos $100.');
});

it('el aviso del ajuste dice el precio por unidad que se cobra, al 100', function () {
    $antes = [['product_id' => 1, 'name' => 'Arroz', 'quantity' => 2, 'price' => 1400]];
    $despues = [['product_id' => 1, 'name' => 'Arroz', 'quantity' => 2, 'price' => 1150]];

    $texto = (string) PreordenDelChat::resumenDelAjuste($antes, $despues, 2800, 2400);

    expect($texto)->toContain('Arroz: $1.400 → $1.200 c/u')->not->toContain('$1.150');
});
