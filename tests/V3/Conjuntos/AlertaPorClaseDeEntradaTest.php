<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// Al mediodía: las entradas de hace horas siguen siendo de hoy y la prueba no depende del reloj.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00', 'America/Bogota')));
afterEach(fn () => Carbon::setTestNow());

function entradaHaceMinutos(Conjunto $c, string $clase, int $minutos): int
{
    return (int) DB::table('complex_entries')->insertGetId([
        'complex_id' => $c->id, 'kind' => $clase, 'method' => 'manual', 'visitor_name' => 'Entra '.$clase,
        'created_at' => now()->subMinutes($minutos)->toIso8601String(),
        'updated_at' => now()->subMinutes($minutos)->toIso8601String(),
    ]);
}

/** @return array<int, bool> */
function demoradosDe(array $respuesta): array
{
    return collect($respuesta['data'])->mapWithKeys(fn ($e) => [(int) $e['id'] => (bool) $e['demorado']])->all();
}

it('sin valores propios el domiciliario se demora a los 10 minutos y la visita a las 4 horas', function () {
    $c = Conjunto::armar();
    $domi = entradaHaceMinutos($c, 'courier', 11);
    $otraApp = entradaHaceMinutos($c, 'external_delivery', 11);
    $visita = entradaHaceMinutos($c, 'visitor', 11);
    $visitaLarga = entradaHaceMinutos($c, 'visitor', 240);
    $domiReciente = entradaHaceMinutos($c, 'courier', 9);
    Sanctum::actingAs($c->celador);

    $adentro = $this->getJson('/v1/conjunto/porteria/adentro')->assertOk()
        ->assertJsonPath('horas_alerta', 4)->assertJsonPath('minutos_alerta_domiciliario', 10)
        ->assertJsonPath('demorados', 3)->json();

    $marcas = demoradosDe($adentro);
    expect($marcas[$domi])->toBeTrue()->and($marcas[$otraApp])->toBeTrue()->and($marcas[$visitaLarga])->toBeTrue()
        ->and($marcas[$visita])->toBeFalse()->and($marcas[$domiReciente])->toBeFalse();

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/resumen')->assertOk()
        ->assertJsonPath('hoy.demorados', 3)->assertJsonPath('hoy.demorados_domiciliarios', 2)
        ->assertJsonPath('hoy.horas_alerta', 4)->assertJsonPath('hoy.minutos_alerta_domiciliario', 10);
    $this->getJson('/v1/conjunto/me')->assertOk()
        ->assertJsonPath('complex.minutos_alerta_domiciliario', 10)->assertJsonPath('complex.horas_alerta_adentro', 4);
});

it('el administrador fija sus propios tiempos y la portería los respeta', function () {
    $c = Conjunto::armar();
    $domi = entradaHaceMinutos($c, 'courier', 11);
    $visita = entradaHaceMinutos($c, 'visitor', 90);
    Sanctum::actingAs($c->dueno);

    $this->putJson('/v1/conjunto/perfil', [
        'name' => 'Torres del Parque', 'minutos_alerta_domiciliario' => 20, 'horas_alerta_adentro' => 1,
    ])->assertOk()->assertJsonPath('complex.minutos_alerta_domiciliario', 20)
        ->assertJsonPath('complex.horas_alerta_adentro', 1);
    expect(DB::table('residential_complexes')->where('id', $c->id)->value('courier_alert_minutes'))->toBe(20);

    $adentro = $this->getJson('/v1/conjunto/porteria/adentro')->assertOk()
        ->assertJsonPath('minutos_alerta_domiciliario', 20)->assertJsonPath('horas_alerta', 1)
        ->assertJsonPath('demorados', 1)->json();
    expect(demoradosDe($adentro)[$domi])->toBeFalse()->and(demoradosDe($adentro)[$visita])->toBeTrue();

    $this->getJson('/v1/conjunto/resumen')->assertOk()
        ->assertJsonPath('hoy.demorados', 1)->assertJsonPath('hoy.demorados_domiciliarios', 0);
});

it('el celador no cambia los tiempos del aviso', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->celador);

    $this->putJson('/v1/conjunto/perfil', ['name' => 'Otro nombre', 'minutos_alerta_domiciliario' => 60])
        ->assertForbidden();
    expect(DB::table('residential_complexes')->where('id', $c->id)->value('courier_alert_minutes'))->toBeNull();
});

it('los minutos del domiciliario van de 1 a 1440', function (mixed $valor) {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);

    $this->putJson('/v1/conjunto/perfil', ['name' => 'Torres', 'minutos_alerta_domiciliario' => $valor])
        ->assertUnprocessable()->assertJsonValidationErrors('minutos_alerta_domiciliario');
})->with([0, 1441, -5, 'diez']);

it('sin minutos propios se vuelve a los 10 de la plataforma', function () {
    $c = Conjunto::armar(['courier_alert_minutes' => 30]);
    Sanctum::actingAs($c->dueno);

    $this->putJson('/v1/conjunto/perfil', ['name' => 'Torres', 'minutos_alerta_domiciliario' => null])
        ->assertOk()->assertJsonPath('complex.minutos_alerta_domiciliario', 10);
});
