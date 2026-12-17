<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

/** @return array{0: int, 1: list<int>} el negocio y sus reseñas (5 y 1 estrellas) */
function negocioConDosResenasV3(): array
{
    $negocio = Tiendas::crear(['name' => 'Reseñada (prueba)']);
    $ids = [];
    foreach ([[5, 'Excelente'], [1, 'Comentario ofensivo']] as [$nota, $texto]) {
        $vecino = Personas::con(1);
        Sanctum::actingAs($vecino);
        $ids[] = (int) test()->postJson('/v1/reviews/store', [
            'user_id' => $vecino->getKey(), 'type' => 'business', 'id' => $negocio->getKey(),
            'qualification' => $nota, 'comment' => $texto,
        ])->assertCreated()->json('review.reviews_id');
    }

    return [(int) $negocio->getKey(), $ids];
}

function notaDelNegocioV3(int $id): string
{
    return (string) DB::table('businesses')->where('id', $id)->value('qualification');
}

it('ocultar saca la reseña de la app, de la nota del negocio y deja quién, cuándo y por qué', function () {
    [$negocio, [$buena, $mala]] = negocioConDosResenasV3();
    expect(notaDelNegocioV3($negocio))->toBe('3.00');

    $gestor = Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]);
    Sanctum::actingAs($gestor);
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$mala], 'motivo' => 'Insulto'])
        ->assertOk()->assertJsonPath('applied', 1);

    $fila = DB::table('business_reviews')->where('id', $mala)->first();
    expect($fila->hidden_reason)->toBe('Insulto')->and((int) $fila->hidden_by)->toBe((int) $gestor->getKey())
        ->and($fila->hidden_at)->not->toBeNull()
        ->and(notaDelNegocioV3($negocio))->toBe('5.00');

    $enLaApp = collect($this->postJson('/v1/reviews/business/by', ['business_id' => $negocio])->assertOk()->json());
    expect($enLaApp->pluck('comment')->all())->toBe(['Excelente']);

    $ficha = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio])->assertOk()->json();
    expect(collect($ficha['reviews'])->pluck('comment')->all())->toBe(['Excelente']);
});

it('restaurar la devuelve tal cual y la nota vuelve a contarla', function () {
    [$negocio, [, $mala]] = negocioConDosResenasV3();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$mala], 'motivo' => 'Revisar'])->assertOk();

    $this->postJson('/v1/admin/reviews/restaurar', ['scope' => 'business', 'ids' => [$mala]])->assertOk();

    $fila = DB::table('business_reviews')->where('id', $mala)->first();
    expect($fila->hidden_at)->toBeNull()->and($fila->hidden_reason)->toBeNull()
        ->and(notaDelNegocioV3($negocio))->toBe('3.00');

    // Restaurar una visible u ocultar una oculta no es un éxito silencioso.
    $this->postJson('/v1/admin/reviews/restaurar', ['scope' => 'business', 'ids' => [$mala]])->assertStatus(409);
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [999999999], 'motivo' => 'x y z'])
        ->assertNotFound();
});

it('ocultar pide motivo, ámbito moderable y permiso de gestión', function () {
    [, [$buena]] = negocioConDosResenasV3();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$buena]])->assertUnprocessable();
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'user', 'ids' => [$buena], 'motivo' => 'no aplica'])
        ->assertUnprocessable();

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$buena], 'motivo' => 'Insulto'])
        ->assertForbidden();
});

it('en lote oculta en una transacción y dice cuáles fallaron', function () {
    [$negocio, [$buena, $mala]] = negocioConDosResenasV3();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$mala], 'motivo' => 'Primera'])->assertOk();

    $r = $this->postJson('/v1/admin/reviews/ocultar', [
        'scope' => 'business', 'ids' => [$buena, $mala, 999999999], 'motivo' => 'Spam en tanda',
    ])->assertOk()->assertJsonPath('applied', 1)->assertJsonPath('applied_ids', [$buena]);

    expect(collect($r->json('failed'))->pluck('id')->all())->toEqualCanonicalizing([$mala, 999999999])
        ->and(DB::table('business_reviews')->where('id', $mala)->value('hidden_reason'))->toBe('Primera')
        // Sin reseñas visibles la nota vuelve a 0, como al borrarlas.
        ->and(notaDelNegocioV3($negocio))->toBe('0.00');
});

it('el listado del panel filtra por ocultas y cuenta cuántas hay', function () {
    [$negocio, [$buena, $mala]] = negocioConDosResenasV3();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/reviews/ocultar', ['scope' => 'business', 'ids' => [$mala], 'motivo' => 'Insulto'])->assertOk();

    $ocultas = $this->getJson("/v1/admin/reviews?scope=business&business_id={$negocio}&visibilidad=ocultas")->assertOk();
    expect(collect($ocultas->json('data'))->pluck('reviews_id')->all())->toBe([$mala])
        ->and($ocultas->json('data.0.hidden_reason'))->toBe('Insulto')
        ->and($ocultas->json('data.0.hidden_by_name'))->not->toBeNull();

    $todas = $this->getJson("/v1/admin/reviews?scope=business&business_id={$negocio}")->assertOk();
    expect($todas->json('summary.ocultas'))->toBe(1)->and($todas->json('summary.total'))->toBe(2);

    $visibles = $this->getJson("/v1/admin/reviews?scope=business&business_id={$negocio}&visibilidad=visibles")->assertOk();
    expect(collect($visibles->json('data'))->pluck('reviews_id')->all())->toBe([$buena]);

    // El ámbito de usuarios no se modera: el listado sigue respondiendo como antes.
    $this->getJson('/v1/admin/reviews?scope=user&visibilidad=ocultas')->assertOk();
});
