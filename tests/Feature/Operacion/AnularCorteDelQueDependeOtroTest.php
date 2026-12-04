<?php

use App\Models\Area;
use App\Models\Operacion\CashMovement;
use App\Models\Operacion\Settlement;
use App\Models\Rol;
use App\Models\User;
use App\Services\CreditoDeTienda;
use App\Services\LiquidacionService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// El corte nocturno deja un borrador por día: anular el de ayer no daña el de hoy que salió de él.
function contadorDeCortes(): void
{
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create([
        'rol' => 4, 'area_id' => Area::where('code', 'contabilidad')->firstOrFail()->id, 'access_level' => 'gestor',
    ]));
}

function ventaParaCorte(array $datos): int
{
    return DB::table('orderssales')->insertGetId(array_merge([
        'subtotal' => 0, 'domicilio' => 0, 'discount' => 0, 'domiciliary_fee' => 0, 'platform_fee' => 0,
        'cash_due' => 0, 'sale_date' => now(), 'state' => 4, 'payment_state' => 'paid',
    ], $datos, ['total' => ($datos['subtotal'] ?? 0) + ($datos['domicilio'] ?? 0)]), 'orderSales_id');
}

function corteDeUnDia(string $tipo, int $id, string $dia): Settlement
{
    return app(LiquidacionService::class)->generar($tipo, $id, $dia, $dia);
}

/** Ayer la tienda vendió solo a crédito (−2.300) y el corte de hoy se llevó ese rojo. */
function tiendaConRojoArrastrado(): array
{
    DB::table('payment_methods')->insertOrIgnore([
        ['methods_id' => 1, 'name' => 'Efectivo', 'state' => 1],
        ['methods_id' => CreditoDeTienda::METODO, 'name' => 'Crédito de la tienda', 'state' => 1],
    ]);
    $negocio = DB::table('business')->insertGetId(['name' => 'Tienda', 'qualification' => 0, 'state' => 1], 'busines_id');
    $ayer = now()->subDay()->toDateString();
    ventaParaCorte(['busines_id' => $negocio, 'methods_id' => CreditoDeTienda::METODO, 'subtotal' => 10000,
        'domicilio' => 2000, 'platform_fee' => 300, 'sale_date' => $ayer.' 10:00:00']);
    $rojo = corteDeUnDia('business', $negocio, $ayer);
    ventaParaCorte(['busines_id' => $negocio, 'methods_id' => 1, 'subtotal' => 20000, 'platform_fee' => 600]);
    $hoy = corteDeUnDia('business', $negocio, now()->toDateString());

    return [$negocio, $rojo, $hoy];
}

/** Ayer cobró 2.000 en efectivo y ganó 5.000 (sin rojo); el corte de hoy partió de ese saldo. */
function domiciliarioQueParteDeAyer(): array
{
    Rol::firstOrCreate(['rol_id' => 3], ['name' => 'domiciliario', 'guard_name' => 'web']);
    $domi = DB::table('domiciliary')->insertGetId([
        'user_id' => User::factory()->create(['rol' => 3])->user_id, 'available' => 1, 'qualification' => 0, 'state' => 1,
    ], 'domiciliary_id');
    $ayer = now()->subDay()->toDateString();
    $pedido = ventaParaCorte(['domiciliary_id' => $domi, 'domiciliary_fee' => 5000, 'sale_date' => $ayer.' 10:00:00']);
    CashMovement::create(['domiciliary_id' => $domi, 'type' => CashMovement::RECAUDO, 'amount' => 2000, 'order_id' => $pedido]);
    $previo = corteDeUnDia('domiciliary', $domi, $ayer);
    ventaParaCorte(['domiciliary_id' => $domi, 'domiciliary_fee' => 500]);
    $hoy = corteDeUnDia('domiciliary', $domi, now()->toDateString());

    return [$domi, $previo, $hoy];
}

test('anular el corte en rojo que hoy arrastró no le cobra la deuda dos veces a la tienda', function () {
    [$negocio, $rojo, $hoy] = tiendaConRojoArrastrado();
    expect($hoy->carried_from_id)->toBe($rojo->id);
    contadorDeCortes();

    $this->putJson("/v1/admin/settlements/{$rojo->id}", ['state' => Settlement::ANULADA])
        ->assertStatus(422)->assertJsonPath('message', 'Otro corte posterior partió de este. Anula primero el más reciente.');
    $this->deleteJson("/v1/admin/settlements/{$rojo->id}")->assertStatus(422);

    expect(Settlement::find($rojo->id)->state)->toBe(Settlement::BORRADOR)
        ->and(app(CreditoDeTienda::class)->deudaDeLaTienda($negocio))->toBe(0.0);
});

test('tampoco se anula ya aprobado si otro corte vivo partió de él', function () {
    [, $rojo] = tiendaConRojoArrastrado();
    $rojo->update(['state' => Settlement::APROBADA]);
    contadorDeCortes();

    $this->putJson("/v1/admin/settlements/{$rojo->id}", ['state' => Settlement::ANULADA])->assertStatus(422);

    expect(Settlement::find($rojo->id)->state)->toBe(Settlement::APROBADA);
});

test('anulado primero el más reciente, el anterior se anula como siempre', function () {
    [, $rojo, $hoy] = tiendaConRojoArrastrado();
    $rojo->update(['state' => Settlement::APROBADA]);
    contadorDeCortes();

    $this->putJson("/v1/admin/settlements/{$hoy->id}", ['state' => Settlement::ANULADA])->assertOk();
    $this->putJson("/v1/admin/settlements/{$rojo->id}", ['state' => Settlement::ANULADA])->assertOk();
});

test('anular el corte del que partió el saldo del domiciliario no pierde su efectivo', function () {
    [$domi, $previo, $hoy] = domiciliarioQueParteDeAyer();
    expect($hoy->carried_from_id)->toBeNull()->and((float) $hoy->cash_charged)->toBe(0.0);
    contadorDeCortes();

    $this->putJson("/v1/admin/settlements/{$previo->id}", ['state' => Settlement::ANULADA])->assertStatus(422);
    $this->deleteJson("/v1/admin/settlements/{$previo->id}")->assertStatus(422);

    expect(Settlement::find($previo->id)->state)->toBe(Settlement::BORRADOR);
});

test('el último corte del domiciliario se sigue borrando', function () {
    [, , $hoy] = domiciliarioQueParteDeAyer();
    contadorDeCortes();

    $this->deleteJson("/v1/admin/settlements/{$hoy->id}")->assertOk();
});
