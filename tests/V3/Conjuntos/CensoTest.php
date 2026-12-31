<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Identidad\BajaDeLaCuenta;
use App\Services\Identidad\CopiaDeLosDatos;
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
        ->assertExactJson(['data' => ['plate' => 'ABC123', 'type' => 'carro', 'description' => 'Mazda gris', 'tower' => '1', 'apartment' => '101']]);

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

it('quien se muda se lleva su censo y el que llega no lo ve', function () {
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
        ->and(app(CensoDelConjunto::class)->podar())->toBeGreaterThanOrEqual(1)
        ->and(ComplexCensus::where('complex_id', $c->id)->count())->toBe(0);
});

it('sin confirmar o con el módulo apagado no responde, y el menú tampoco lo muestra', function () {
    $c = conCenso();
    Sanctum::actingAs($c->vecino('1', '101', false));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertForbidden();
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/me')->assertJsonPath('permissions.placas.view', true)->assertJsonMissingPath('permissions.censo');

    app(ModulosDelConjunto::class)->cambiar($c->id, 'censo', false, (int) $c->dueno->getKey());
    $this->getJson('/v1/conjunto/me')->assertJsonMissingPath('permissions.placas');
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/censo')->assertForbidden();
    Sanctum::actingAs($c->vecino('1', '102'));
    $this->getJson('/v1/mi-conjunto/censo')->assertForbidden();
});

it('sale en la copia de sus datos y se borra con la cuenta', function () {
    $c = conCenso();
    Sanctum::actingAs($ana = $c->vecino('1', '101'));
    $this->putJson('/v1/mi-conjunto/censo', censoCon('ABC123'))->assertOk();
    $secciones = collect(app(CopiaDeLosDatos::class)->de((int) $ana->getKey())['secciones'] ?? []);
    expect($secciones->firstWhere('titulo', 'Datos de tu apartamento')['filas'] ?? [])->toHaveCount(3);
    app(BajaDeLaCuenta::class)->repasar((int) $ana->getKey());
    expect(ComplexCensus::where('complex_id', $c->id)->count())->toBe(0);
});
