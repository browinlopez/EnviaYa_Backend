<?php

use App\Http\Controllers\Auth\AccesoBiometricoController;
use App\Http\Controllers\Negocio\DocumentosDelDomiciliarioController;
use App\Models\Marketing\Coupon;
use App\Models\Operacion\CashDeposit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;

// Literales y no constantes: son valores guardados en filas; cambiarlos deja huérfanas las viejas.
function comoSistemaDeVocabulario(): User
{
    $u = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs($u);

    return $u;
}

// Con el literal: si el nombre cambia, apagar la huella diría éxito con el token vivo.
test('desactivar la huella borra el token que ya estaba emitido', function () {
    $u = Personas::con(1);

    // Como lo tiene hoy la base: el nombre escrito, no la constante.
    $u->createToken('biometrico', ['biometrico']);

    expect(DB::table('personal_access_tokens')
        ->where('tokenable_id', $u->getKey())
        ->where('name', 'biometrico')
        ->count())->toBe(1);

    Sanctum::actingAs($u);
    deleteJson('/v1/biometrico')->assertSuccessful();

    // Con el nombre cambiado, esto seguiría en 1 y la respuesta diría «desactivado».
    expect(DB::table('personal_access_tokens')
        ->where('tokenable_id', $u->getKey())
        ->where('name', 'biometrico')
        ->count())->toBe(0);
});

test('la habilidad y el nombre del token biometrico valen lo que la base guarda', function () {
    // Nadie llama a tokenCan() todavía: se fija el vocabulario guardado en abilities.
    $clase = AccesoBiometricoController::class;

    expect($clase::NOMBRE_TOKEN)->toBe('biometrico')
        ->and($clase::HABILIDAD)->toBe('biometrico');
});

test('el canal de un deposito no se confunde con su estado', function () {
    // Canal y estado son columnas distintas; pisados, el panel del tendero pierde los depósitos.
    expect(CashDeposit::CONSIGNACION)->toBe('bank_deposit');
    expect(CashDeposit::MOSTRADOR)->toBe('store_counter');
    expect(CashDeposit::CANALES_DE_ANTES)->toBe(['bank_deposit' => 'consignacion', 'store_counter' => 'mostrador']);

    $canales = [CashDeposit::CONSIGNACION, CashDeposit::MOSTRADOR];
    $estados = [CashDeposit::PENDIENTE, CashDeposit::CONFIRMADA, CashDeposit::RECHAZADA];

    expect(count(array_unique($canales)))->toBe(2)
        ->and(array_intersect($canales, $estados))->toBe([]);
});

test('los tres tipos de cupon son los que el panel manda', function () {
    // CuponRequest valida contra Coupon::TIPOS: perder un miembro impide crear ese cupón.
    expect(Coupon::TIPO_PORCENTAJE)->toBe('percent');
    expect(Coupon::TIPO_FIJO)->toBe('fixed');
    expect(Coupon::TIPO_ENVIO_GRATIS)->toBe('free_shipping');

    expect(Coupon::TIPOS)->toBe(['percent', 'fixed', 'free_shipping']);
    expect(count(array_unique(Coupon::TIPOS)))->toBe(3);
});

test('se puede crear un cupon de cada tipo', function (string $tipo, float $valor) {
    comoSistemaDeVocabulario();

    // Con el tipo escrito, como lo manda el panel; con la constante ambos lados saldrían de ella.
    postJson('/v1/admin/marketing/coupons', [
        'code' => 'PRUEBA-'.strtoupper(substr($tipo, 0, 4)),
        'type' => $tipo,
        'value' => $valor,
        'starts_at' => now()->toDateString(),
        'ends_at' => now()->addMonth()->toDateString(),
    ])->assertSuccessful();
})->with([
    'porcentaje' => ['percent', 10.0],
    'monto fijo' => ['fixed', 5000.0],
    'envio gratis' => ['free_shipping', 0.0],
]);

test('un tipo de cupon inventado se rechaza', function () {
    comoSistemaDeVocabulario();

    // Control: el 422 tiene que ser por el tipo, no por cualquier otro campo.
    postJson('/v1/admin/marketing/coupons', [
        'code' => 'PRUEBA-RARO',
        'type' => 'dos_por_uno',
        'value' => 10.0,
        'starts_at' => now()->toDateString(),
        'ends_at' => now()->addMonth()->toDateString(),
    ])->assertStatus(422)->assertJsonValidationErrors('type');
});

test('los seis papeles del domiciliario son los que se piden', function () {
    // Un tipo fuera de la lista no se puede subir: el panel lo vería como papel faltante.
    $clase = DocumentosDelDomiciliarioController::class;

    expect($clase::TIPOS)->toBe(['cedula', 'licencia', 'soat', 'tecnomecanica', 'arl', 'eps']);
    expect(count(array_unique($clase::TIPOS)))->toBe(6);

    // CON_VENCIMIENTO es privada: el subconjunto no se puede comprobar desde aquí.
});
