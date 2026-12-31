<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\User;
use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// Nadie paga una multa sin haber sido avisado, oído y sin poder apelar.
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow('2027-03-01 10:00:00');
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{Conjunto, User, int} */
function conMultas(): array
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera', 'recaudo', 'convivencia'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    $ana = $c->vecino('1', '101');
    test()->travel(1)->minutes();
    Sanctum::actingAs($c->dueno);
    $id = test()->postJson('/v1/conjunto/convivencia', [
        'tower' => '1', 'apartment' => '101', 'category' => 'ruido', 'subject' => 'Música', 'description' => 'El sábado', 'happened_at' => now()->subHour()->toIso8601String(),
    ])->assertCreated()->json('id');

    return [$c, $ana, $id];
}

function decision(array $mas = []): array
{
    return $mas + ['amount' => 200000, 'reason' => 'Es la tercera vez este mes.', 'decided_by' => 'consejo', 'decided_on' => now()->toDateString(), 'minutes' => 'Acta 14'];
}

function multar(string $que, int $id, array $datos = [])
{
    return test()->postJson("/v1/conjunto/convivencia/{$id}/multa".($que === '' ? '' : "/{$que}"), $datos);
}

function cobrado(Conjunto $c): float
{
    Sanctum::actingAs($c->dueno);

    return (float) test()->getJson('/v1/conjunto/cartera')->assertOk()->json('totales.total');
}

function multada(): array
{
    [$c, $ana, $id] = conMultas();
    test()->putJson('/v1/conjunto/convivencia/multas/ajustes', ['is_on' => true, 'answer_days' => 5, 'appeal_days' => 30])->assertOk();
    multar('advertir', $id, ['rule' => 'Artículo 40, ruido'])->assertOk();
    test()->travel(6)->days();
    multar('', $id, decision())->assertOk();

    return [$c, $ana, $id];
}

it('sin prenderlas, sin aviso o sin dar tiempo de responder no hay multa', function () {
    [$c, $ana, $id] = conMultas();
    multar('advertir', $id, ['rule' => 'Artículo 40, ruido'])->assertStatus(409);
    $this->putJson('/v1/conjunto/convivencia/multas/ajustes', ['is_on' => true, 'answer_days' => 5, 'appeal_days' => 30])->assertOk();
    multar('', $id, decision())->assertStatus(409);
    multar('advertir', $id, ['rule' => 'Artículo 40, ruido'])->assertOk();
    multar('', $id, decision())->assertStatus(409)->assertJsonPath('message', 'El apartamento puede responder hasta el 06/03/2027. La multa se decide después.');
    Sanctum::actingAs($ana);
    $this->getJson("/v1/mi-conjunto/convivencia/{$id}")->assertJsonPath('data.fine_rule', 'Artículo 40, ruido')->assertJsonPath('data.fine', null);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/mensajes", ['body' => 'No fuimos nosotros'])->assertCreated();
    Sanctum::actingAs($c->dueno);
    multar('', $id, decision(['decided_on' => '2027-02-20']))->assertStatus(409);
    multar('', $id, decision())->assertOk();
    multar('', $id, decision())->assertStatus(409);
    $this->postJson("/v1/conjunto/convivencia/{$id}/cerrar", ['body' => 'Listo'])->assertStatus(409);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => str_starts_with($j->mensaje, 'Hay una decisión') && ! str_contains($j->mensaje, 'multa'));
    // Nada se cobra mientras se pueda apelar.
    expect(cobrado($c))->toBe(0.0);
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/convivencia/multas/ajustes')->assertForbidden();
});

it('si nadie apela queda en firme al vencer el plazo y se cobra una sola vez', function () {
    [$c, $ana, $id] = multada();
    $this->travel(30)->days();
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    expect(cobrado($c))->toBe(0.0);
    $this->travel(1)->days();
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    expect(cobrado($c))->toBe(200000.0);
    $this->getJson("/v1/conjunto/convivencia/{$id}")->assertJsonPath('data.status', 'cerrado')->assertJsonPath('data.fine.status', 'en_firme');
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/apelar", ['body' => 'Ya es tarde'])->assertStatus(409);
    // El cobro solo se quita desde el llamado, para que no queden diciendo cosas distintas.
    Sanctum::actingAs($c->dueno);
    $cargo = $this->getJson('/v1/conjunto/cartera')->json('data.0.items.0.charge_id');
    $this->postJson("/v1/conjunto/cuotas/cargos/{$cargo}/anular", ['motivo' => 'Fue un error'])->assertStatus(409);
    multar('anular', $id, ['motivo' => 'Era de otro apartamento'])->assertOk();
    expect(cobrado($c))->toBe(0.0);
});

it('apelada no se cobra hasta resolverla: se reduce, nunca sube, o se revoca', function () {
    [$c, $ana, $id] = multada();
    Sanctum::actingAs($c->vecino('1', '102'));
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/apelar", ['body' => 'No es mía'])->assertNotFound();
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/apelar", ['body' => 'Era el del 103'])->assertCreated();
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/apelar", ['body' => 'Otra vez'])->assertStatus(409);
    $this->travel(60)->days();
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    expect(cobrado($c))->toBe(0.0);
    $this->getJson('/v1/conjunto/convivencia')->assertJsonPath('data.0.fine_status', 'apelada')->assertJsonPath('data.0.status', 'respondido');
    $r = ['answer' => 'Se oyó al apartamento.', 'minutes' => 'Acta 15'];
    multar('resolver', $id, $r + ['decision' => 'reducir', 'amount' => 300000])->assertStatus(409);
    multar('resolver', $id, $r + ['decision' => 'reducir', 'amount' => 80000])->assertOk();
    expect(cobrado($c))->toBe(80000.0);

    [$c, $ana, $id] = multada();
    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/convivencia/{$id}/apelar", ['body' => 'Era el del 103'])->assertCreated();
    Sanctum::actingAs($c->dueno);
    multar('resolver', $id, $r + ['decision' => 'revocar'])->assertOk();
    expect(cobrado($c))->toBe(0.0);
    $this->getJson("/v1/conjunto/convivencia/{$id}")->assertJsonPath('data.fine.status', 'revocada')->assertJsonPath('data.status', 'cerrado');
});

it('no pasa de dos cuotas del apartamento, y no genera intereses', function () {
    [$c, $ana, $id] = conMultas();
    $this->putJson('/v1/conjunto/convivencia/multas/ajustes', ['is_on' => true, 'answer_days' => 5, 'appeal_days' => 3])->assertOk();
    $this->putJson('/v1/conjunto/cuotas', ['is_on' => false, 'mode' => 'igual', 'equal_amount' => 90000, 'concept' => 'Cuota', 'charge_day' => 1])->assertOk();
    $this->putJson('/v1/conjunto/recaudo/ajustes', ['due_day' => 10])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/mora', ['late_on' => true, 'grace_days' => 0])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-04', 'rate' => 2])->assertOk();
    multar('advertir', $id, ['rule' => 'Artículo 40, ruido'])->assertOk();
    $this->travel(6)->days();
    multar('', $id, decision())->assertStatus(409);
    multar('', $id, decision(['amount' => 180000]))->assertOk();
    $this->travel(4)->days();
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    Carbon::setTestNow('2027-05-01 10:00:00');
    $this->artisan('conjuntos:cobros')->assertSuccessful();
    expect(cobrado($c))->toBe(180000.0);
});
