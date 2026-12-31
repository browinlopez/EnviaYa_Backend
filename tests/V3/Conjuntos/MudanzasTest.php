<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexMove;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Conjuntos\MudanzasDelConjunto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// De fábrica, una mudanza a la vez en todo el conjunto; cada apartamento ve solo la suya.
beforeEach(function () {
    Queue::fake();
    // Un lunes a las 7 a. m.: ese día y los siguientes hay turnos.
    $this->travelTo(Carbon::parse('2027-03-01 07:00', (string) config('app.timezone')));
});

function conMudanzas(bool $conAprobacion = true): Conjunto
{
    $c = Conjunto::armar();
    app(ModulosDelConjunto::class)->cambiar($c->id, 'mudanzas', true, (int) $c->dueno->getKey());
    Sanctum::actingAs($c->dueno);
    test()->putJson('/v1/conjunto/mudanzas/ajustes', [
        'weekdays' => [6, 1, 2, 3, 4, 5], 'opens_at' => '08:00', 'closes_at' => '17:00', 'slot_minutes' => 180, 'requires_approval' => $conAprobacion,
    ])->assertOk()->assertJsonPath('data.weekdays', [1, 2, 3, 4, 5, 6]);

    return $c;
}

function mudanzaEl(string $cuando, string $placa = 'abc 123'): array
{
    return ['direction' => 'entrada', 'starts_at' => Carbon::parse($cuando, (string) config('app.timezone'))->toIso8601String(), 'plate' => $placa];
}

it('con aprobación espera respuesta, y aprobar una rechaza las demás del mismo turno', function () {
    $c = conMudanzas();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $deAna = $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated()->assertJsonPath('status', 'pendiente')->json('id');
    expect(ComplexMove::whereKey($deAna)->value('plate'))->toBe('ABC123');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'mudanza_por_aprobar');
    Sanctum::actingAs($beto = $c->vecino('1', '102'));
    $deBeto = $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated()->json('id');
    $this->postJson("/v1/mi-conjunto/mudanzas/{$deAna}/cancelar")->assertNotFound();
    $this->getJson('/v1/mi-conjunto/mudanzas')->assertJsonCount(1, 'data')->assertJsonPath('ajustes.requires_approval', true);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/mudanzas?estado=pendiente')->assertJsonCount(2, 'data');
    $this->postJson("/v1/conjunto/mudanzas/{$deAna}/aprobar")->assertOk();
    $this->postJson("/v1/conjunto/mudanzas/{$deBeto}/aprobar")->assertStatus(409);
    $this->getJson('/v1/conjunto/mudanzas')->assertJsonCount(1, 'data')->assertJsonPath('data.0.apartment', '101');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'mudanza_rechazada' && $j->vecinos === [(int) $beto->getKey()]);

    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/mudanzas/{$deAna}/cancelar")->assertOk();
    $this->postJson("/v1/mi-conjunto/mudanzas/{$deAna}/cancelar")->assertStatus(409);
});

it('sin aprobación se confirma sola y el turno queda tomado, aunque cambie la duración', function () {
    $c = conMudanzas(false);
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated()->assertJsonPath('status', 'confirmada');
    Sanctum::actingAs($beto = $c->vecino('1', '102'));
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertStatus(409);
    $this->getJson('/v1/mi-conjunto/mudanzas/turnos?dia=2027-03-02')->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.libre', false)->assertJsonPath('data.1.libre', true)->assertJsonMissing(['apartment' => '101']);

    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/mudanzas/ajustes', ['weekdays' => [2], 'opens_at' => '08:00', 'closes_at' => '17:00', 'slot_minutes' => 120, 'requires_approval' => false])->assertOk();
    Sanctum::actingAs($beto);
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 10:00'))->assertStatus(409);
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 12:00'))->assertCreated();
});

it('solo en días y turnos del conjunto, hasta un año y máximo dos por apartamento', function () {
    $c = conMudanzas();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/mudanzas/turnos?dia=2027-03-07')->assertOk()->assertJsonCount(0, 'data');
    foreach (['2027-03-07 08:00', '2027-03-02 09:15', '2027-02-26 08:00', '2028-06-01 08:00'] as $mala) {
        $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl($mala))->assertStatus(422);
    }
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated();
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertStatus(422);
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-03 08:00'))->assertCreated();
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-04 08:00'))->assertStatus(422);
});

it('el celador solo ve las confirmadas de hoy y no decide; otro conjunto no ve ni toca nada', function () {
    $c = conMudanzas();
    $otro = conMudanzas();
    Sanctum::actingAs($c->dueno);
    $hoy = $this->postJson('/v1/conjunto/mudanzas', mudanzaEl('2027-03-01 08:00') + ['tower' => '1', 'apartment' => '101'])->assertCreated()->json('id');
    $this->postJson('/v1/conjunto/mudanzas', mudanzaEl('2027-03-01 08:00') + ['tower' => '1', 'apartment' => '102'])->assertStatus(409);
    $this->postJson('/v1/conjunto/mudanzas', mudanzaEl('2027-03-02 08:00') + ['tower' => '1', 'apartment' => '102'])->assertCreated();
    Sanctum::actingAs($c->vecino('2', '201'));
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-01 11:00'))->assertCreated();

    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/mudanzas?estado=pendiente')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.plate', 'ABC123');
    $this->getJson('/v1/conjunto/me')->assertJsonPath('permissions.mudanzas.manage', false);
    $this->postJson("/v1/conjunto/mudanzas/{$hoy}/cancelar")->assertForbidden();
    $this->getJson('/v1/conjunto/mudanzas/ajustes')->assertForbidden();

    Sanctum::actingAs($otro->dueno);
    $this->getJson('/v1/conjunto/mudanzas')->assertJsonCount(0, 'data');
    foreach (['aprobar', 'rechazar', 'cancelar'] as $accion) {
        $this->postJson("/v1/conjunto/mudanzas/{$hoy}/{$accion}")->assertNotFound();
    }
});

it('la placa se olvida a los 90 días', function () {
    $c = conMudanzas(false);
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated();
    $this->travel(92)->days();
    expect(app(MudanzasDelConjunto::class)->olvidarPlacas())->toBe(1);
});

it('con cupo para dos entran dos y la tercera no; las que esperan solo se rechazan al llenarse', function () {
    $c = conMudanzas();
    Sanctum::actingAs($c->dueno);
    $ajustes = ['weekdays' => [1, 2, 3, 4, 5, 6], 'opens_at' => '08:00', 'closes_at' => '17:00', 'slot_minutes' => 180, 'requires_approval' => true];
    $this->putJson('/v1/conjunto/mudanzas/ajustes', ['max_at_once' => 11] + $ajustes)->assertStatus(422);
    $this->putJson('/v1/conjunto/mudanzas/ajustes', ['max_at_once' => 2, 'max_per_unit' => 1] + $ajustes)->assertOk()->assertJsonPath('data.max_at_once', 2);
    $ids = collect(['101', '102', '103'])->map(function ($apto) use ($c) {
        Sanctum::actingAs($c->vecino('1', $apto));

        return $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-02 08:00'))->assertCreated()->json('id');
    });
    $this->postJson('/v1/mi-conjunto/mudanzas', mudanzaEl('2027-03-03 08:00'))->assertStatus(422)
        ->assertJsonPath('message', 'Tu apartamento ya tiene una mudanza pendiente. Cancélala para pedir otra.');

    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/mudanzas/{$ids[0]}/aprobar")->assertOk();
    expect(ComplexMove::whereKey($ids[2])->value('status'))->toBe('pendiente');
    $this->postJson("/v1/conjunto/mudanzas/{$ids[1]}/aprobar")->assertOk();
    expect(ComplexMove::whereKey($ids[2])->value('status'))->toBe('rechazada');
    $this->postJson('/v1/conjunto/mudanzas', mudanzaEl('2027-03-02 08:00') + ['tower' => '1', 'apartment' => '104'])->assertStatus(409);
});

it('apagado no responde en la app ni en el panel', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/mudanzas')->assertForbidden();
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/mudanzas')->assertForbidden()->assertJsonPath('reason', 'modulo_apagado');
});
