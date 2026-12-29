<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

afterEach(fn () => Carbon::setTestNow());

function entraCarro(Conjunto $c, string $hora, array $datos = []): int
{
    Carbon::setTestNow(Carbon::parse($hora, 'America/Bogota'));
    Sanctum::actingAs($c->celador);

    return test()->postJson('/v1/conjunto/porteria/visitantes', $datos + [
        'kind' => 'visitante', 'visitor_name' => 'Marta', 'tower' => '3', 'apartment' => '301', 'vehicle_plate' => 'ABC123',
    ])->assertCreated()->json('entry_id');
}

it('suena desde las 5:30 p. m. y con 3 horas adentro, lo que llegue más tarde', function (string $entra, string $antes, string $suena) {
    Carbon::setTestNow(Carbon::parse($entra, 'America/Bogota'));
    $c = Conjunto::armar();
    $c->enTurno();
    $id = entraCarro($c, $entra);
    $avisos = fn () => DB::table('notifications')->where('type', 'vehiculo_sin_salir')
        ->whereIn('user_id', [$c->celador->getKey(), $c->dueno->getKey()])->count();
    $alarma = fn () => collect(test()->getJson('/v1/conjunto/porteria/adentro')->assertOk()->json('data'))->firstWhere('id', $id)['alarma_vehiculo'];

    Carbon::setTestNow(Carbon::parse($antes, 'America/Bogota'));
    $this->artisan('porteria:vehiculos-sin-salir')->assertSuccessful();
    expect($avisos())->toBe(0)->and($alarma())->toBeFalse();

    Carbon::setTestNow(Carbon::parse($suena, 'America/Bogota'));
    $this->artisan('porteria:vehiculos-sin-salir')->assertSuccessful();
    $this->artisan('porteria:vehiculos-sin-salir')->assertSuccessful();
    expect($avisos())->toBe(2)->and($alarma())->toBeTrue();
})->with([
    'entró en la mañana' => ['2026-12-28 10:00', '2026-12-28 17:29', '2026-12-28 17:30'],
    'entró en la tarde' => ['2026-12-28 16:00', '2026-12-28 18:59', '2026-12-28 19:00'],
    'pasó la medianoche' => ['2026-12-28 22:00', '2026-12-29 00:59', '2026-12-29 01:00'],
]);

it('no suena sin placa, con la salida marcada ni por un domicilio de otra app', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-28 10:00', 'America/Bogota'));
    $c = Conjunto::armar();
    $c->enTurno();
    entraCarro($c, '2026-12-28 10:00', ['vehicle_plate' => null]);
    entraCarro($c, '2026-12-28 10:00', ['kind' => 'domicilio_externo']);
    $salio = entraCarro($c, '2026-12-28 10:00');
    Carbon::setTestNow(Carbon::parse('2026-12-28 15:00', 'America/Bogota'));
    $this->putJson("/v1/conjunto/porteria/entradas/{$salio}/salida")->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-12-28 20:00', 'America/Bogota'));
    $this->artisan('porteria:vehiculos-sin-salir')->assertSuccessful();
    expect(DB::table('notifications')->where('type', 'vehiculo_sin_salir')->where('user_id', $c->dueno->getKey())->count())->toBe(0);
    $this->getJson('/v1/conjunto/porteria/adentro')->assertOk()->assertJsonPath('alarmas_vehiculo', 0);
});
