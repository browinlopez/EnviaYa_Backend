<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\IdempotencyKey;
use App\Models\Product\ProductBusiness;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: User, 1: ProductBusiness} */
function tiendaConArroz(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    return [$dueno, Surtido::oferta($negocio, 3500, 10)];
}

function venderArroz(ProductBusiness $arroz, string $clave, int $cuantos = 1): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => $cuantos]],
        'forma_de_pago' => 'efectivo', 'cash_tendered' => 50000,
    ], ['Idempotency-Key' => $clave]);
}

function ventasDeMostrador(ProductBusiness $arroz): int
{
    return DB::table('sales')->where('business_id', $arroz->business_id)->where('channel', 'pos')->count();
}

it('la misma venta con la misma clave se anota una vez y repite la respuesta', function () {
    [, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();

    $primera = venderArroz($arroz, $clave)->assertCreated();
    $segunda = venderArroz($arroz, $clave)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($segunda->json('data.venta_id'))->toBe($primera->json('data.venta_id'))
        ->and(ventasDeMostrador($arroz))->toBe(1);
});

it('la misma clave con otra venta se rechaza y no anota nada más', function () {
    [, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();

    venderArroz($arroz, $clave)->assertCreated();
    venderArroz($arroz, $clave, 3)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(ventasDeMostrador($arroz))->toBe(1);
});

it('mientras la primera sigue en curso, la segunda recibe 409 y no ejecuta', function () {
    [$dueno, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();
    IdempotencyKey::create([
        'user_id' => $dueno->getKey(), 'idempotency_key' => $clave, 'method' => 'POST',
        'path' => 'v1/negocio/ventas-mostrador', 'fingerprint' => str_repeat('0', 64), 'expires_at' => now()->addDay(),
    ]);

    venderArroz($arroz, $clave)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_IN_PROGRESS');

    expect(ventasDeMostrador($arroz))->toBe(0);
});

it('una clave que no es UUID se rechaza y sin clave dos envíos son dos ventas', function () {
    [, $arroz] = tiendaConArroz();

    venderArroz($arroz, 'abc')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
    expect(ventasDeMostrador($arroz))->toBe(0);

    venderArroz($arroz, '')->assertCreated();
    venderArroz($arroz, '')->assertCreated();
    expect(ventasDeMostrador($arroz))->toBe(2);
});

it('una venta rechazada no gasta la clave: el reintento corregido entra', function () {
    [, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();

    test()->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [], 'forma_de_pago' => 'efectivo'], ['Idempotency-Key' => $clave])
        ->assertStatus(422);
    venderArroz($arroz, $clave)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect(ventasDeMostrador($arroz))->toBe(1);
});

it('a las 24 horas la clave vence y vuelve a ejecutar', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00', 'America/Bogota'));
    [, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();

    venderArroz($arroz, $clave)->assertCreated();
    Carbon::setTestNow(Carbon::parse('2026-11-25 12:00:01', 'America/Bogota'));
    venderArroz($arroz, $clave)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect(ventasDeMostrador($arroz))->toBe(2)
        ->and(IdempotencyKey::where('idempotency_key', $clave)->count())->toBe(1);
});

it('la clave es de cada usuario: otra tienda con la misma clave no recibe la venta ajena', function () {
    [, $arroz] = tiendaConArroz();
    $clave = (string) Str::uuid();
    venderArroz($arroz, $clave)->assertCreated();

    [, $otro] = tiendaConArroz();
    venderArroz($otro, $clave)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect(ventasDeMostrador($arroz))->toBe(1)->and(ventasDeMostrador($otro))->toBe(1);
});

it('el mismo abono al fiado con la misma clave baja la deuda una sola vez', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();
    $clave = (string) Str::uuid();

    Sanctum::actingAs($e->dueno);
    foreach ([1, 2] as $_) {
        $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 5000], ['Idempotency-Key' => $clave])
            ->assertCreated()->assertJsonPath('cupo.usado', 9000);
    }

    expect(DB::table('store_credit_movements')->where('type', 'repayment')->count())->toBe(1);
});

it('el mismo gasto con la misma clave se anota una vez', function () {
    [, $arroz] = tiendaConArroz();
    $clave = ['Idempotency-Key' => (string) Str::uuid()];
    $gasto = ['tipo' => 'arriendo', 'monto' => 800000, 'frecuencia' => 'mensual'];

    $this->postJson('/v1/negocio/gastos', $gasto, $clave)->assertCreated();
    $this->postJson('/v1/negocio/gastos', $gasto, $clave)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect(DB::table('business_expenses')->where('business_id', $arroz->business_id)->count())->toBe(1);
});

it('las rutas que mueven dinero llevan el middleware', function () {
    $conClave = collect(Route::getRoutes())
        ->filter(fn ($r) => in_array('idempotente', $r->gatherMiddleware(), true))
        ->map(fn ($r) => implode('|', array_diff($r->methods(), ['HEAD'])).' '.$r->uri())
        ->sort()->values()->all();

    expect($conClave)->toContain(
        'POST v1/admin/payments/{id}/sin-capturar/asignar',
        'POST v1/admin/payments/{id}/sin-capturar/descartar',
        'POST v1/admin/payments/{id}/sin-capturar/devolver',
        'POST v1/negocio/creditos/{userId}/abonos',
        'POST v1/negocio/gastos',
        'POST v1/negocio/ventas-mostrador',
        'POST v1/negocio/ventas-mostrador/{id}/cancelar',
        'POST v1/orders/orders',
    );
});

it('la poda borra solo las claves vencidas', function () {
    [$dueno] = tiendaConArroz();
    foreach (['vencida' => -1, 'viva' => 1] as $nombre => $horas) {
        IdempotencyKey::create([
            'user_id' => $dueno->getKey(), 'idempotency_key' => (string) Str::uuid(), 'method' => 'POST',
            'path' => $nombre, 'fingerprint' => str_repeat('0', 64), 'expires_at' => now()->addHours($horas),
        ]);
    }

    $this->artisan('model:prune', ['--model' => [IdempotencyKey::class]])->assertSuccessful();

    expect(IdempotencyKey::where('user_id', $dueno->getKey())->pluck('path')->all())->toBe(['viva']);
});

it('el pedido de la app con la misma clave y otro carrito se rechaza y no crea nada', function () {
    $e = Pedidos::armar();
    $clave = ['Idempotency-Key' => (string) Str::uuid()];

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [], $clave)->assertCreated();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], [], $clave)->assertStatus(422)
        ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1);
});
