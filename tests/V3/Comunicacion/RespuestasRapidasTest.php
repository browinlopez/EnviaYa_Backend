<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Las respuestas rápidas del chat son del negocio: se listan, crean, editan y retiran sin borrar.

it('el negocio crea, lista, edita, apaga y retira sus respuestas rápidas', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/respuestas-rapidas')->assertOk()
        ->assertExactJson(['propias' => false, 'data' => []]);

    $hola = $this->postJson('/v1/negocio/respuestas-rapidas', ['texto' => '  ¡Hola, vecino!  '])->assertCreated()
        ->assertJsonPath('data.texto', '¡Hola, vecino!')->assertJsonPath('data.orden', 1)
        ->assertJsonPath('data.activa', true)->json('data.id');
    $camino = $this->postJson('/v1/negocio/respuestas-rapidas', ['texto' => 'Va en camino', 'orden' => 0])
        ->assertCreated()->json('data.id');
    $this->postJson('/v1/negocio/respuestas-rapidas', ['texto' => '   '])->assertStatus(422);

    $this->getJson('/v1/negocio/respuestas-rapidas')->assertOk()->assertJsonPath('propias', true)
        ->assertJsonPath('data.0.texto', 'Va en camino')->assertJsonPath('data.1.texto', '¡Hola, vecino!');

    $this->putJson("/v1/negocio/respuestas-rapidas/{$hola}", ['texto' => '¡Hola! Ya revisamos', 'activa' => false])
        ->assertOk()->assertJsonPath('data.texto', '¡Hola! Ya revisamos')->assertJsonPath('data.activa', false);

    $this->deleteJson("/v1/negocio/respuestas-rapidas/{$camino}")->assertOk();
    $this->putJson("/v1/negocio/respuestas-rapidas/{$camino}", ['texto' => 'Otra'])->assertNotFound();

    // Borrado suave: la fila sigue, con fecha de retiro, y la lista ya no la trae.
    expect(DB::table('chat_quick_replies')->where('id', $camino)->value('deleted_at'))->not->toBeNull()
        ->and(DB::table('chat_quick_replies')->where('business_id', $negocio->id)->count())->toBe(2);
    $this->getJson('/v1/negocio/respuestas-rapidas')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('propias', true);
});

it('otro negocio no ve ni toca las respuestas ajenas, y un comprador no entra', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [$otro] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $id = $this->postJson('/v1/negocio/respuestas-rapidas', ['texto' => 'Solo mía'])->assertCreated()->json('data.id');

    Sanctum::actingAs($otro);
    $this->getJson('/v1/negocio/respuestas-rapidas')->assertOk()->assertJsonPath('data', []);
    $this->putJson("/v1/negocio/respuestas-rapidas/{$id}", ['texto' => 'Robada'])->assertNotFound();
    $this->deleteJson("/v1/negocio/respuestas-rapidas/{$id}")->assertNotFound();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/negocio/respuestas-rapidas')->assertForbidden();
    $this->postJson('/v1/negocio/respuestas-rapidas', ['texto' => 'Hola'])->assertForbidden();

    expect(DB::table('chat_quick_replies')->where('id', $id)->value('body'))->toBe('Solo mía')
        ->and(DB::table('chat_quick_replies')->where('id', $id)->value('business_id'))->toBe((int) $negocio->id);
});
