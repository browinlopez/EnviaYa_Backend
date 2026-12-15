<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Las reseñas de antes de 000030 no tenían pedido y `has_review` seguía en 0: se atan si no hay duda.
beforeEach(fn () => Queue::fake());

function rellenarResenasViejas(): void
{
    (require base_path('database/migrations_v3/2026_12_15_000031_las_resenas_viejas_recuperan_su_pedido.php'))->up();
}

function comprador(Pedidos $e): int
{
    return (int) DB::table('buyers')->where('user_id', $e->vecino->getKey())->value('id');
}

/** @param  array<string, mixed>  $extra */
function resenaVieja(string $tabla, Pedidos $e, array $extra = []): int
{
    $de = $tabla === 'business_reviews' ? ['business_id' => $e->negocio->getKey()] : ['courier_id' => Flota::domiId($e->domi)];

    // Calificada un rato después de la entrega, como en la app.
    $cuando = ['created_at' => now()->addMinutes(5)];

    return (int) DB::table($tabla)->insertGetId([...$de, 'buyer_id' => comprador($e), 'qualification' => 5, ...$cuando, ...$extra]);
}

it('la reseña vieja con un solo pedido entregado se ata a él, de la tienda y del domiciliario', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $tienda = resenaVieja('business_reviews', $e);
    $domi = resenaVieja('courier_reviews', $e);

    rellenarResenasViejas();

    expect(DB::table('business_reviews')->where('id', $tienda)->value('sale_id'))->toBe($id)
        ->and(DB::table('courier_reviews')->where('id', $domi)->value('sale_id'))->toBe($id);
    Sanctum::actingAs($e->vecino);
    $pedido = collect($this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])->assertOk()->json('orders'))
        ->firstWhere('order_id', $id);
    expect($pedido['has_review'])->toBe(1);

    rellenarResenasViejas();
    expect(DB::table('business_reviews')->where('sale_id', $id)->count())->toBe(1);
});

it('con duda no se ata: dos pedidos, dos reseñas, o la reseña anterior a la entrega', function () {
    $e = Pedidos::armar();
    $uno = Flota::despachado($e);
    Flota::entregar($e, $uno, $e->domi);
    $dos = Flota::despachado($e);
    Flota::entregar($e, $dos, $e->domi);
    $conDosPedidos = resenaVieja('business_reviews', $e);

    $otra = Pedidos::armar();
    $solo = Flota::despachado($otra);
    Flota::entregar($otra, $solo, $otra->domi);
    $repetidas = [resenaVieja('courier_reviews', $otra), resenaVieja('courier_reviews', $otra)];
    $antes = resenaVieja('business_reviews', $otra, ['created_at' => now()->subDay()]);

    rellenarResenasViejas();

    expect(DB::table('business_reviews')->whereIn('id', [$conDosPedidos, $antes])->whereNotNull('sale_id')->count())->toBe(0)
        ->and(DB::table('courier_reviews')->whereIn('id', $repetidas)->whereNotNull('sale_id')->count())->toBe(0);
});

it('el pedido que ya tiene reseña no se le da a otra', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    resenaVieja('business_reviews', $e, ['sale_id' => $id]);
    $vieja = resenaVieja('business_reviews', $e);

    rellenarResenasViejas();

    expect(DB::table('business_reviews')->where('id', $vieja)->value('sale_id'))->toBeNull();
});
