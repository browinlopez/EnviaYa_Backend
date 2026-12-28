<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\MediosDePago;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;

beforeEach(function () {
    Ajustes::olvidar();
    Datafono::falso();
    Datafono::encender();
});

// Cada medio como lo deja el Administrador: apagado, solo cuentas de prueba o encendido.
function medioDelMostrador(int $metodo, string $estado): void
{
    DB::table('payment_methods')->where('id', $metodo)
        ->update(['status' => $estado === MediosDePago::APAGADO ? 0 : 1, 'only_testers' => $estado === MediosDePago::PRUEBAS]);
    MediosDePago::olvidar();
}

/** @return list<string> */
function formasDelMostrador(): array
{
    return array_column(test()->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()->json('data'), 'forma');
}

function ventaDelMostradorCon(int $productoId, string $forma): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => 1]], 'forma_de_pago' => $forma,
    ], ['Idempotency-Key' => (string) Str::uuid()]);
}

it('con todo encendido salen las tres formas en orden, con su medio y los datáfonos', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $datafono = Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()->assertExactJson(['data' => [
        ['forma' => 'efectivo', 'label' => 'Efectivo', 'metodo' => 1],
        ['forma' => 'qr', 'label' => 'QR', 'metodo' => 5],
        ['forma' => 'datafono', 'label' => 'Datáfono', 'metodo' => 8,
            'datafonos' => [['id' => $datafono, 'name' => 'Datáfono SERIAL-A', 'en_mostrador' => false]], 'del_mostrador' => null],
    ]]);
});

it('con el QR apagado no sale y anotar con QR da 422 sin abrir la venta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    medioDelMostrador(5, MediosDePago::APAGADO);
    Sanctum::actingAs($dueno);

    expect(formasDelMostrador())->toBe(['efectivo']);
    ventaDelMostradorCon($arroz->product_id, 'qr')->assertStatus(422)->assertJsonPath('code', 'forma_apagada')
        ->assertJsonPath('message', 'Ese medio de pago no está activo. Cobra de otra forma.');
    expect(DB::table('sales')->where('business_id', $negocio->id)->count())->toBe(0);
});

it('el datáfono en «solo cuentas de prueba» sale solo a la cuenta de prueba', function () {
    [$prueba, $suya] = Tiendas::conDueno();
    [$otro, $ajena] = Tiendas::conDueno();
    Datafono::guardar($suya->id, 'SERIAL-A');
    Datafono::guardar($ajena->id, 'SERIAL-B');
    $arroz = Surtido::oferta($ajena, 3500, 10);
    DB::table('payment_test_accounts')->insert(['user_id' => $prueba->getKey()]);
    medioDelMostrador(8, MediosDePago::PRUEBAS);

    Sanctum::actingAs($prueba);
    expect(formasDelMostrador())->toBe(['efectivo', 'qr', 'datafono']);

    Sanctum::actingAs($otro);
    expect(formasDelMostrador())->toBe(['efectivo', 'qr']);
    ventaDelMostradorCon($arroz->product_id, 'datafono')->assertStatus(422)->assertJsonPath('code', 'forma_apagada');
    expect(Datafono::$enviados)->toBe([]);
});

it('sin un datáfono guardado no sale el datáfono aunque esté encendido', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    expect(formasDelMostrador())->toBe(['efectivo', 'qr']);
});

it('el efectivo sale y se cobra siempre, aun con todo lo demás apagado', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    DB::table('payment_methods')->update(['status' => 0, 'only_testers' => false]);
    MediosDePago::olvidar();
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()
        ->assertExactJson(['data' => [['forma' => 'efectivo', 'label' => 'Efectivo', 'metodo' => 1]]]);
    ventaDelMostradorCon($arroz->product_id, 'efectivo')->assertCreated()->assertJsonPath('data.forma_de_pago', 'efectivo');
});

it('si apagan el datáfono mientras la venta espera, reenviarla da 422', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $venta = (int) ventaDelMostradorCon($arroz->product_id, 'datafono')->assertCreated()->json('data.venta_id');

    medioDelMostrador(8, MediosDePago::APAGADO);
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/cobro-datafono", ['medio' => 'tarjeta'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('code', 'forma_apagada');
    expect(Datafono::$enviados)->toHaveCount(1);
});
