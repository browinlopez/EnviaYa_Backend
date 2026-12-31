<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\RegistroDeVisita;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\InvitacionesDeVisita;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Identidad\BajaDeLaCuenta;
use App\Services\Identidad\CopiaDeLosDatos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// El vecino declara, la administración revisa y la portería solo reconoce placas revisadas.
beforeEach(fn () => Queue::fake());

function conCenso(): Conjunto
{
    $c = Conjunto::armar();
    app(ModulosDelConjunto::class)->cambiar($c->id, 'censo', true, (int) $c->dueno->getKey());

    return $c;
}

function censoCon(string ...$placas): array
{
    return [
        'tenure' => 'propietario',
        'vehicles' => array_map(fn ($p) => ['type' => 'carro', 'plate' => $p, 'description' => 'Mazda gris'], $placas),
        'pets' => [['type' => 'perro', 'name' => 'Lucas', 'breed' => null]],
    ];
}

function enTurno(Conjunto $c): void
{
    Sanctum::actingAs($c->celador);
    test()->postJson('/v1/conjunto/turno/iniciar')->assertSuccessful();
}

it('la placa solo sale en portería cuando la administración la revisa', function () {
    $c = conCenso();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/censo')->assertOk()->assertJsonPath('data', null);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('abc-123'))->assertOk()
        ->assertJsonPath('data.status', 'por_revisar')->assertJsonPath('data.vehicles.0.plate', 'ABC123')->assertJsonPath('data.vehicles.0.reviewed', false);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'censo_por_revisar');

    enTurno($c);
    $this->getJson('/v1/conjunto/porteria/placa?placa=ABC123')->assertOk()->assertJsonPath('data', null);
    $this->getJson('/v1/conjunto/censo')->assertForbidden();

    Sanctum::actingAs($c->dueno);
    $r = $this->getJson('/v1/conjunto/censo?estado=por_revisar&placa=c12')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('totales.carros', 1)->assertJsonPath('totales.mascotas', 1)->assertJsonPath('totales.apartamentos', 100);
    expect($r->getContent())->not->toContain($ana->email)->not->toContain($ana->name);
    $this->postJson("/v1/conjunto/censo/{$r->json('data.0.id')}/revisar")->assertOk();
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'censo_revisado' && $j->vecinos === [(int) $ana->getKey()]);

    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/porteria/placa?placa=abc%20123')->assertOk()
        ->assertExactJson(['data' => ['kind' => 'residente', 'plate' => 'ABC123', 'type' => 'carro', 'description' => 'Mazda gris', 'tower' => '1', 'apartment' => '101', 'visitor' => null, 'status' => null]]);

    // Cambiar la mascota no saca el carro revisado; uno nuevo sí espera.
    Sanctum::actingAs($ana);
    $this->putJson('/v1/mi-conjunto/censo', ['pets' => []] + censoCon('ABC123', 'XYZ987'))->assertOk()->assertJsonPath('data.vehicles.0.reviewed', true);
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/porteria/placa?placa=ABC123')->assertJsonPath('data.apartment', '101');
    $this->getJson('/v1/conjunto/porteria/placa?placa=XYZ987')->assertJsonPath('data', null);
});

it('con nota vuelve al vecino y sus placas dejan de valer', function () {
    $c = conCenso();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    $id = ComplexCensus::where('complex_id', $c->id)->value('id');
    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/censo/{$id}/revisar")->assertOk();
    $this->postJson("/v1/conjunto/censo/{$id}/revisar", ['nota' => 'Falta la moto'])->assertOk();
    expect(app(CensoDelConjunto::class)->deQuienEs($c->id, 'ABC123'))->toBeNull();
    $this->getJson('/v1/conjunto/censo')->assertJsonPath('data.0.status', 'por_corregir')->assertJsonPath('data.0.review_note', 'Falta la moto');
});

it('una placa es de un solo apartamento y un conjunto no toca el censo de otro', function () {
    $c = conCenso();
    $otro = conCenso();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    Sanctum::actingAs($beto = $c->vecino('1', '102'));
    $this->getJson('/v1/mi-conjunto/censo')->assertJsonPath('data', null);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC-123'))->assertStatus(409);
    expect(ComplexCensus::where('submitted_by', $beto->getKey())->exists())->toBeFalse();
    $this->putJson('/v1/mi-conjunto/censo', censoCon('AAA111', 'aaa-111'))->assertStatus(422);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('A1'))->assertStatus(422);

    $id = ComplexCensus::where('complex_id', $c->id)->value('id');
    Sanctum::actingAs($otro->dueno);
    $this->getJson('/v1/conjunto/censo')->assertJsonCount(0, 'data');
    $this->postJson("/v1/conjunto/censo/{$id}/revisar")->assertNotFound();
    enTurno($otro);
    $this->getJson('/v1/conjunto/porteria/placa?placa=ABC123')->assertJsonPath('data', null);
});

it('al mudarse el censo se desactiva sin borrarse, y el que llega empieza de cero', function () {
    $c = conCenso();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    app(CensoDelConjunto::class)->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->value('id'), (int) $c->dueno->getKey(), null);

    $this->travel(1)->days();
    DB::table('complex_unit_memberships')->where('user_id', $ana->getKey())->update(['ended_at' => now()]);
    $this->getJson('/v1/mi-conjunto/censo')->assertForbidden();
    $nuevo = $c->vecino('1', '101');
    DB::table('complex_unit_memberships')->where('user_id', $nuevo->getKey())->update(['started_at' => now()]);
    Sanctum::actingAs($nuevo);
    $this->getJson('/v1/mi-conjunto/censo')->assertOk()->assertJsonPath('data', null);
    expect(app(CensoDelConjunto::class)->deQuienEs($c->id, 'ABC123'))->toBeNull()
        ->and(app(CensoDelConjunto::class)->totales($c->id)['censados'])->toBe(0)
        ->and(app(CensoDelConjunto::class)->desactivarLosDeQuienesSeFueron())->toBeGreaterThanOrEqual(1)
        ->and(ComplexCensus::where('complex_id', $c->id)->whereNotNull('ended_at')->count())->toBe(1)
        ->and(DB::table('complex_vehicles')->where('complex_id', $c->id)->whereNotNull('ended_at')->value('plate'))->toBe('ABC123');
    // La placa quedó libre: el carro pudo venderse al vecino de al lado.
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk()->assertJsonPath('data.vehicles.0.reviewed', false);
    expect(ComplexCensus::where('complex_id', $c->id)->count())->toBe(2);
});

it('sin confirmar o con el módulo apagado no responde, y el menú tampoco lo muestra', function () {
    $c = conCenso();
    Sanctum::actingAs($c->vecino('1', '101', false));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertForbidden();
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/me')->assertJsonPath('permissions.placas.view', true)->assertJsonMissingPath('permissions.censo');

    app(ModulosDelConjunto::class)->cambiar($c->id, 'censo', false, (int) $c->dueno->getKey());
    $this->getJson('/v1/conjunto/me')->assertJsonPath('permissions.placas.view', true);
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/censo')->assertForbidden();
    Sanctum::actingAs($c->vecino('1', '102'));
    $this->getJson('/v1/mi-conjunto/censo')->assertForbidden();
});

it('sale en la copia de sus datos y al cerrar la cuenta la placa deja de valer y el censo se borra a los seis meses', function () {
    $c = conCenso();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    $secciones = collect(app(CopiaDeLosDatos::class)->de((int) $ana->getKey())['secciones'] ?? []);
    expect($secciones->firstWhere('titulo', 'Datos de tu apartamento')['filas'] ?? [])->toHaveCount(3);
    $censo = app(CensoDelConjunto::class);
    $censo->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->value('id'), (int) $c->dueno->getKey(), null);
    expect($censo->deQuienEs($c->id, 'ABC123'))->not->toBeNull();
    app(BajaDeLaCuenta::class)->anonimizar($ana);
    expect($censo->deQuienEs($c->id, 'ABC123'))->toBeNull()
        ->and(app(BajaDeLaCuenta::class)->loQueQueda((int) $ana->getKey())['casos_del_conjunto'])->toBe(0);
    $this->travel(5)->months();
    $censo->borrarLosDeCuentasCerradas();
    expect(ComplexCensus::where('complex_id', $c->id)->count())->toBe(1);
    $this->travel(32)->days();
    $censo->borrarLosDeCuentasCerradas();
    expect(ComplexCensus::where('complex_id', $c->id)->count())->toBe(0);
});

it('quitar un carro lo desactiva y volverlo a poner pide otra revisión', function () {
    $c = conCenso();
    Sanctum::actingAs($c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    app(CensoDelConjunto::class)->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->value('id'), (int) $c->dueno->getKey(), null);
    $this->putJson('/v1/mi-conjunto/censo', censoCon())->assertOk()->assertJsonCount(0, 'data.vehicles')->assertJsonCount(1, 'data.pets');
    expect(DB::table('complex_vehicles')->where('complex_id', $c->id)->whereNotNull('ended_at')->count())->toBe(1)
        ->and(DB::table('complex_pets as p')->join('complex_censuses as c', 'c.id', '=', 'p.census_id')->where('c.complex_id', $c->id)->count())->toBe(1);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk()->assertJsonPath('data.vehicles.0.reviewed', false);
});

it('cada conjunto pone sus topes; al bajarlos avisa solo a quien queda pasado y debe quitar los que sobran', function () {
    $c = conCenso();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $this->getJson('/v1/mi-conjunto/censo')->assertJsonPath('topes', ['max_cars' => 10, 'max_motorcycles' => 10, 'max_pets' => 10]);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('AAA111', 'BBB222'))->assertOk();
    Sanctum::actingAs($beto = $c->vecino('1', '102'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('DDD444'))->assertOk();
    foreach (ComplexCensus::where('complex_id', $c->id)->pluck('id') as $id) {
        app(CensoDelConjunto::class)->revisa($c->id, (int) $id, (int) $c->dueno->getKey(), null);
    }

    $topes = ['max_cars' => 1, 'max_motorcycles' => 2, 'max_pets' => 1];
    Sanctum::actingAs($c->celador);
    $this->putJson('/v1/conjunto/censo/ajustes', $topes)->assertForbidden();
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/censo/ajustes', ['max_cars' => 21] + $topes)->assertStatus(422);
    $this->putJson('/v1/conjunto/censo/ajustes', $topes)->assertOk()->assertJsonPath('avisados', 1);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'censo_sobra' && $j->vecinos === [(int) $ana->getKey()] && str_contains($j->mensaje, 'quitar 1 carro de'));
    // Guardar lo mismo no vuelve a avisar.
    $this->putJson('/v1/conjunto/censo/ajustes', $topes)->assertOk()->assertJsonPath('avisados', 0);
    $this->getJson('/v1/conjunto/censo?pasados=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.apartment', '101')
        ->assertJsonPath('data.0.sobran.max_cars', 1)->assertJsonPath('totales.pasados', 1)->assertJsonPath('topes', $topes);
    // Mientras corrige, nadie queda por fuera de la portería.
    expect(app(CensoDelConjunto::class)->deQuienEs($c->id, 'BBB222'))->not->toBeNull();

    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/censo')->assertJsonPath('data.sobran.max_cars', 1);
    $this->putJson('/v1/mi-conjunto/censo', censoCon('AAA111', 'BBB222'))->assertStatus(409)
        ->assertJsonPath('message', 'Tu conjunto permite máximo 1 carro por apartamento.');
    $moto = ['type' => 'moto', 'plate' => 'MOT12A'];
    $this->putJson('/v1/mi-conjunto/censo', ['vehicles' => [censoCon('AAA111')['vehicles'][0], $moto]] + censoCon())->assertOk()
        ->assertJsonPath('data.sobran.max_cars', 0)->assertJsonPath('data.vehicles.0.reviewed', true);
});

it('la portería reconoce el vehículo que la visita avisó, solo hoy y aunque no haya censo', function () {
    $c = Conjunto::armar();
    $otro = Conjunto::armar();
    $ana = $c->vecino('2', '302');
    $unidad = Conjunto::residencias($ana)[0]['unidad'];
    $visita = app(InvitacionesDeVisita::class)->crear((int) $ana->getKey(), $unidad, CarbonImmutable::now(), 'Reunión');
    RegistroDeVisita::create([
        'invitation_id' => $visita->id, 'name' => 'Beto Ruiz', 'document' => '1000000001', 'phone' => '3000000001',
        'vehicle' => 'moto', 'plate' => 'HJK21F', 'policy_version' => '1', 'accepted_at' => now(),
    ]);

    enTurno($c);
    $this->getJson('/v1/conjunto/porteria/placa?placa=hjk-21f')->assertOk()->assertExactJson(['data' => [
        'kind' => 'visitante', 'plate' => 'HJK21F', 'type' => 'moto', 'description' => null, 'tower' => '2', 'apartment' => '302',
        'visitor' => 'Beto Ruiz', 'status' => 'por_llegar',
    ]]);
    enTurno($otro);
    $this->getJson('/v1/conjunto/porteria/placa?placa=HJK21F')->assertJsonPath('data', null);

    $visita->update(['cancelled_at' => now()]);
    expect(app(CensoDelConjunto::class)->deQuienEs($c->id, 'HJK21F'))->toBeNull();
    $visita->update(['cancelled_at' => null, 'visit_date' => now()->subDay()->toDateString()]);
    expect(app(CensoDelConjunto::class)->deQuienEs($c->id, 'HJK21F'))->toBeNull();
});
