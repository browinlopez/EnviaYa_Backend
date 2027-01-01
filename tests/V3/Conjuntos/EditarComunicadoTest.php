<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAnnouncement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Un comunicado publicado se corrige: el vecino ve el texto nuevo y nadie recibe otro aviso.
beforeEach(fn () => Queue::fake());

// Publica y deja el aviso en la campana del vecino, como lo haría la cola.
function publicadoConAviso(Conjunto $c, array $datos): int
{
    Sanctum::actingAs($c->dueno);
    $id = test()->postJson('/v1/conjunto/cartelera', $datos)->assertCreated()->json('data.id');
    Queue::pushed(AvisarAlConjunto::class)->each(fn (AvisarAlConjunto $j) => $j->handle());

    return (int) $id;
}

it('el administrador corrige un comunicado publicado sin volver a avisar y el vecino ve el nuevo', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('2', '201');
    $id = publicadoConAviso($c, ['title' => 'Corte de agua', 'body' => 'Mañana de 8 a 12.', 'tower' => '2']);
    Queue::fake();

    $this->putJson("/v1/conjunto/cartelera/{$id}", [
        'title' => 'Corte de agua', 'body' => 'Mañana de 9 a 11.', 'is_important' => true, 'tower' => '3', 'audience' => 'propietarios',
    ])->assertOk()->assertJsonPath('data.body', 'Mañana de 9 a 11.')->assertJsonPath('data.is_important', true)
        ->assertJsonPath('data.tower', '2')->assertJsonPath('data.audience', 'todos')->assertJsonPath('data.recipients_count', 1);
    Queue::assertNothingPushed();

    $fila = ComplexAnnouncement::find($id);
    expect($fila->edited_at)->not->toBeNull()->and((int) $fila->edited_by)->toBe((int) $c->dueno->getKey());
    expect(DB::table('notifications')->where('user_id', $ana->getKey())->where('type', 'comunicado_conjunto')->value('message'))
        ->toBe('Corte de agua: Mañana de 9 a 11.');

    $rastro = DB::table('audit.audits_panel')->where('auditable_type', ComplexAnnouncement::class)->where('auditable_id', $id)
        ->where('event', 'comunicado_editado')->sole();
    expect(json_decode($rastro->old_values, true)['body'])->toBe('Mañana de 8 a 12.')
        ->and(json_decode($rastro->new_values, true)['body'])->toBe('Mañana de 9 a 11.')
        ->and((int) $rastro->user_id)->toBe((int) $c->dueno->getKey());

    Sanctum::actingAs($ana);
    $visto = $this->getJson('/v1/mi-conjunto/comunicados')->assertOk()->json('data.0');
    expect($visto['body'])->toBe('Mañana de 9 a 11.')->and($visto['edited_at'])->not->toBeNull();
});

it('no se corrige uno retirado, uno de otro conjunto ni sin título', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    $id = publicadoConAviso($a, ['title' => 'A', 'body' => 'Solo A']);

    $this->putJson("/v1/conjunto/cartelera/{$id}", ['title' => '', 'body' => 'x'])->assertUnprocessable();
    Sanctum::actingAs($b->dueno);
    $this->putJson("/v1/conjunto/cartelera/{$id}", ['title' => 'B', 'body' => 'Ajeno'])->assertNotFound();

    Sanctum::actingAs($a->dueno);
    $this->postJson("/v1/conjunto/cartelera/{$id}/retirar")->assertOk();
    $this->putJson("/v1/conjunto/cartelera/{$id}", ['title' => 'A', 'body' => 'Otra vez'])->assertUnprocessable();
    expect(ComplexAnnouncement::find($id)->body)->toBe('Solo A');
});

it('sin cambios no se marca como editado', function () {
    $c = Conjunto::armar();
    $id = publicadoConAviso($c, ['title' => 'Asamblea', 'body' => 'El sábado.']);

    $this->putJson("/v1/conjunto/cartelera/{$id}", ['title' => 'Asamblea', 'body' => 'El sábado.'])
        ->assertOk()->assertJsonPath('data.edited_at', null);
});

it('el celador no corrige la cartelera', function () {
    $c = Conjunto::armar();
    $id = publicadoConAviso($c, ['title' => 'Asamblea', 'body' => 'El sábado.']);

    Sanctum::actingAs($c->celador);
    $this->putJson("/v1/conjunto/cartelera/{$id}", ['title' => 'x', 'body' => 'y'])->assertForbidden();
});

it('el panel corrige el comunicado de un conjunto, pero no con el id de otro', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    $id = publicadoConAviso($a, ['title' => 'Asamblea', 'body' => 'El sábado.']);

    Sanctum::actingAs(Personas::con(4));
    $this->putJson("/v1/admin/complexes/{$a->id}/cartelera/{$id}", ['title' => 'Asamblea', 'body' => 'El domingo.'])
        ->assertOk()->assertJsonPath('data.body', 'El domingo.')->assertJsonPath('data.id', $id);
    $this->putJson("/v1/admin/complexes/{$b->id}/cartelera/{$id}", ['title' => 'x', 'body' => 'y'])->assertNotFound();
    $this->putJson("/v1/admin/complexes/{$a->id}/cartelera/{$id}", ['body' => 'y'])->assertUnprocessable();
    Queue::assertNotPushed(AvisarAlConjunto::class, fn ($j) => str_contains($j->mensaje, 'domingo'));
});
