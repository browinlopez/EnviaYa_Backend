<?php

use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\Seguridad\ChatReport;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Si el teléfono eligiera a quién denunciar o de qué chat sacar mensajes, leería chats ajenos.

/** @return array{0: User, 1: int} */
function tenderoQueDenuncia(): array
{
    [$u, $negocio] = Tiendas::conDueno(['name' => 'Tienda de la esquina']);

    return [$u, (int) $negocio->getKey()];
}

// Por los modelos y no por la API: así entran tarjetas, domiciliarios y chats de terceros.
function chatEntre(User $uno, User $otro, array $textos = []): int
{
    $chatId = (int) Chat::create(['type' => 'private'])->chat_id;

    foreach ([$uno, $otro] as $quien) {
        ChatParticipant::create([
            'chat_id' => $chatId, 'user_id' => $quien->user_id, 'role_id' => $quien->rol, 'joined_at' => now(),
        ]);
    }

    foreach ($textos as $i => $texto) {
        Message::create([
            'chat_id' => $chatId,
            'user_id' => $otro->user_id,
            'role_id' => $otro->rol,
            'content' => $texto,
            'created_at' => now()->subMinutes(count($textos) - $i),
        ]);
    }

    return $chatId;
}

function reportesDe(int $chatId)
{
    return ChatReport::where('chat_id', $chatId);
}

it('guarda la denuncia con el comprador que el servidor resuelve, no el que mande el telefono', function () {
    [$tendero, $negocio] = tenderoQueDenuncia();
    $comprador = Personas::con(1);
    $chatId = chatEntre($tendero, $comprador, ['Pague o le va mal']);

    Sanctum::actingAs($tendero);
    $r = $this->postJson("/v1/negocio/chats/{$chatId}/reportes", [
        'reason' => 'extorsion',
        'description' => 'Lleva tres días con lo mismo.',
        'reported_user_id' => 99999, // aunque lo intente, esto no se mira
    ]);

    $r->assertCreated();

    $fila = reportesDe($chatId)->firstOrFail();
    expect((int) $fila->reported_user_id)->toBe((int) $comprador->user_id)
        ->and((int) $fila->reported_by)->toBe((int) $tendero->user_id)
        ->and((int) $fila->business_id)->toBe($negocio)
        ->and($fila->reason)->toBe('extorsion')
        ->and($fila->state)->toBe(ChatReport::ABIERTO);
});

it('se lleva los mensajes de ESE chat y no los de otro', function () {
    [$tendero] = tenderoQueDenuncia();
    $comprador = Personas::con(1);
    $otroComprador = Personas::con(1);

    $elChat = chatEntre($tendero, $comprador, ['Esto es lo que dijo']);
    chatEntre($tendero, $otroComprador, ['Esto es de otra conversacion']);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$elChat}/reportes", ['reason' => 'amenazas'])
        ->assertCreated();

    $prueba = reportesDe($elChat)->firstOrFail()->evidence;

    expect($prueba)->toHaveCount(1)
        ->and($prueba[0]['texto'])->toBe('Esto es lo que dijo');
});

it('guarda las tarjetas en prosa y no como JSON', function () {
    [$tendero] = tenderoQueDenuncia();
    $comprador = Personas::con(1);

    $tarjeta = json_encode([
        'type' => 'preorder',
        'items' => [['name' => 'Arroz', 'quantity' => 2, 'price' => 3000]],
        'total' => 6000,
    ]);
    $chatId = chatEntre($tendero, $comprador, [$tarjeta]);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'estafa'])
        ->assertCreated();

    $texto = reportesDe($chatId)->firstOrFail()->evidence[0]['texto'];

    expect($texto)->not->toContain('{')
        ->and($texto)->not->toContain('preorder');
});

it('no deja denunciar una conversacion de la que no eres parte', function () {
    [$tendero] = tenderoQueDenuncia();
    [$ajeno] = tenderoQueDenuncia();
    $comprador = Personas::con(1);

    $chatId = chatEntre($ajeno, $comprador, ['Algo privado entre ellos']);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'extorsion'])
        ->assertForbidden();

    expect(reportesDe($chatId)->count())->toBe(0);
});

it('no deja denunciar a quien no es comprador', function () {
    [$tendero] = tenderoQueDenuncia();
    $domiciliario = Personas::con(3);

    $chatId = chatEntre($tendero, $domiciliario, ['Voy en camino']);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'amenazas'])
        ->assertStatus(422);

    expect(reportesDe($chatId)->count())->toBe(0);
});

it('rechaza un motivo que no esta en el vocabulario', function () {
    [$tendero] = tenderoQueDenuncia();
    $comprador = Personas::con(1);
    $chatId = chatEntre($tendero, $comprador, ['Hola']);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'me_cae_mal'])
        ->assertStatus(422);

    expect(reportesDe($chatId)->count())->toBe(0);
});

it('dos denuncias seguidas del mismo chat son una sola', function () {
    [$tendero] = tenderoQueDenuncia();
    $comprador = Personas::con(1);
    $chatId = chatEntre($tendero, $comprador, ['Pague o le va mal']);

    Sanctum::actingAs($tendero);
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'otro'])
        ->assertCreated();

    // Vuelve a entrar porque no le quedó claro que ya estaba, y esta vez elige el motivo.
    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'extorsion'])
        ->assertOk();

    expect(reportesDe($chatId)->count())->toBe(1)
        ->and(reportesDe($chatId)->firstOrFail()->reason)->toBe('extorsion');
});

it('sin sesion no se denuncia a nadie', function () {
    [$tendero] = tenderoQueDenuncia();
    $comprador = Personas::con(1);
    $chatId = chatEntre($tendero, $comprador, ['Hola']);

    $this->postJson("/v1/negocio/chats/{$chatId}/reportes", ['reason' => 'extorsion'])
        ->assertUnauthorized();
});
