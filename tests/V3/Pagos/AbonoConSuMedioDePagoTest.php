<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\MediosDePago;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Un cliente que debe $14.000 fiados en la tienda; la sesión queda con el dueño.
function debeCatorceMil(): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();
    Sanctum::actingAs($e->dueno);

    return $e;
}

/** @param array<string, mixed> $datos */
function abonarCon(Pedidos $e, array $datos): TestResponse
{
    return test()->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', $datos);
}

it('los medios del abono no traen el fiado aunque la tienda pueda fiar', function () {
    debeCatorceMil();

    $mostrador = array_column($this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()->json('data'), 'forma');
    $abono = array_column($this->getJson('/v1/negocio/creditos/medios-de-abono')->assertOk()->json('data'), 'forma');

    expect($mostrador)->toContain('fiado')->and($abono)->not->toContain('fiado')
        ->and($abono)->toBe(array_values(array_diff($mostrador, ['fiado'])))
        ->and($abono[0])->toBe('efectivo');
});

it('el abono guarda el medio escogido; el fiado o un medio apagado se rechazan', function () {
    $e = debeCatorceMil();

    abonarCon($e, ['amount' => 3000, 'payment_method_id' => 1])->assertCreated();
    abonarCon($e, ['amount' => 2000, 'payment_method_id' => 5])->assertCreated();
    abonarCon($e, ['amount' => 1000, 'payment_method_id' => 7])->assertStatus(422)
        ->assertJsonPath('errors.payment_method_id.0', 'Ese medio de pago no está activo en tu tienda. Escoge otro.');
    // La transferencia ya no está en el Mostrador: tampoco sirve para abonar.
    abonarCon($e, ['amount' => 1000, 'payment_method_id' => 4])->assertStatus(422);
    DB::table('payment_methods')->where('id', 5)->update(['status' => 0]);
    MediosDePago::olvidar();
    abonarCon($e, ['amount' => 1000, 'payment_method_id' => 5])->assertStatus(422);

    $abonos = DB::table('store_credit_movements')->where('type', 'repayment')->orderBy('id')
        ->get(['amount', 'payment_method_id', 'paid_with'])->map(fn ($m) => (array) $m)->all();
    expect($abonos)->toBe([
        ['amount' => '-3000.00', 'payment_method_id' => 1, 'paid_with' => 'efectivo'],
        ['amount' => '-2000.00', 'payment_method_id' => 5, 'paid_with' => null],
    ]);
});

it('el abono en efectivo suma a la caja en su renglón; el de QR va a su medio y el de antes no es efectivo', function () {
    $e = debeCatorceMil();
    $cierre = fn () => $this->getJson('/v1/negocio/cierre-del-dia')->assertOk();
    $antes = (float) $cierre()->json('caja.debes_tener');

    abonarCon($e, ['amount' => 5000, 'payment_method_id' => 1])->assertCreated();
    abonarCon($e, ['amount' => 2000, 'payment_method_id' => 5])->assertCreated();
    // Como mandaba la app de antes: sin medio es «no se sabe».
    abonarCon($e, ['amount' => 1000])->assertCreated();
    // El nombre de antes sigue valiendo.
    abonarCon($e, ['amount' => 500, 'como_pago' => 'efectivo'])->assertCreated();

    $c = $cierre();
    expect((float) $c->json('caja.abonos_fiado_efectivo'))->toBe(5500.0)
        ->and((float) $c->json('caja.debes_tener'))->toBe($antes + 5500.0)
        ->and((float) $c->json('cifras.abonos'))->toBe(8500.0)
        ->and((float) $c->json('cifras.abonos_efectivo'))->toBe(5500.0)
        ->and((float) $c->json('cifras.abonos_sin_dato'))->toBe(1000.0)
        ->and($c->json('cifras.abonos_por_medio'))->toBe([
            ['medio' => 'efectivo', 'label' => 'Efectivo', 'total' => 5500],
            ['medio' => 'qr', 'label' => 'QR', 'total' => 2000],
            ['medio' => 'sin_dato', 'label' => 'Sin decir cómo', 'total' => 1000],
        ]);

    // Tu plata y Lo que entró cuentan lo mismo: los medios del abono suman el renglón de abonos.
    $plata = $this->getJson('/v1/negocio/ingresos')->assertOk();
    $porMedio = collect($plata->json('por_medio_hoy'))->pluck('total', 'medio');
    expect((float) $porMedio['Abonos al fiado'])->toBe(8500.0)
        ->and(array_sum(array_column($plata->json('cifras_hoy.abonos_por_medio'), 'total')))->toEqual(8500)
        ->and((float) $plata->json('hoy_abonos'))->toBe(8500.0);
});

it('otra tienda no puede anotar un abono al cliente ajeno con un medio suyo', function () {
    $e = debeCatorceMil();
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    abonarCon($e, ['amount' => 1000, 'payment_method_id' => 1])->assertStatus(422)
        ->assertJsonPath('message', 'Ese cliente no tiene crédito en tu negocio.');
});
