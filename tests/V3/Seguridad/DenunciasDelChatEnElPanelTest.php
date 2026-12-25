<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Seguridad\ChatReport;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function denunciaDeChat(int $estado = ChatReport::ABIERTO): ChatReport
{
    $tendero = Personas::con(1);
    $comprador = Personas::con(1);
    $chat = DB::table('chats')->insertGetId(['type' => 'private', 'created_at' => now()]);

    return ChatReport::create([
        'chat_id' => $chat, 'reported_by' => $tendero->getKey(), 'reported_user_id' => $comprador->getKey(),
        'reason' => 'extorsion', 'description' => 'Pide plata para no dañar la reseña.',
        'evidence' => [['message_id' => 1, 'user_id' => $comprador->getKey(), 'texto' => 'Paga o verás', 'cuando' => null]],
        'state' => $estado,
    ]);
}

it('el panel lista las denuncias por páginas, filtra las pendientes y las cuenta', function () {
    $abierta = denunciaDeChat();
    $cerrada = denunciaDeChat(ChatReport::CERRADO);
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));

    $r = $this->getJson('/v1/admin/chats/denuncias?pendientes=1&per_page=50')->assertOk();
    $ids = collect($r->json('data'))->pluck('id');
    expect($ids)->toContain($abierta->id)->not->toContain($cerrada->id)
        ->and($r->json('meta'))->not->toBeNull()
        ->and($r->json('summary.pendientes'))->toBeGreaterThanOrEqual(1);

    $fila = collect($r->json('data'))->firstWhere('id', $abierta->id);
    expect($fila['reason'])->toBe('extorsion')->and($fila['chat_id'])->toBe($abierta->chat_id)
        ->and($fila['chat_url'])->toBe('/chats?chat='.$abierta->chat_id);

    $this->getJson("/v1/admin/chats/denuncias/{$abierta->id}")->assertOk()
        ->assertJsonPath('evidence.0.texto', 'Paga o verás')
        ->assertJsonPath('description', 'Pide plata para no dañar la reseña.');

    $this->getJson('/v1/admin/chats/denuncias?state=2&per_page=50')->assertOk()
        ->assertJsonMissing(['id' => $abierta->id]);
});

it('ver pide el módulo chats y revisar pide gestionarlo', function () {
    $d = denunciaDeChat();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/admin/chats/denuncias')->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::CERRADO, 'review_note' => 'Visto'])
        ->assertForbidden();

    expect((int) $d->fresh()->state)->toBe(ChatReport::ABIERTO);
});

it('marcarla revisada guarda la nota, quién la revisó y cuándo; sin nota no se cierra', function () {
    $d = denunciaDeChat();
    $revisor = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs($revisor);

    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::CERRADO])
        ->assertStatus(422)->assertJsonValidationErrors('review_note');

    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::CERRADO, 'review_note' => 'Se bloqueó al comprador.'])
        ->assertOk();

    $fila = DB::table('chat_reports')->where('id', $d->id)->first();
    expect((int) $fila->status)->toBe(ChatReport::CERRADO)
        ->and((int) $fila->reviewed_by)->toBe($revisor->getKey())
        ->and($fila->review_note)->toBe('Se bloqueó al comprador.')
        ->and($fila->closed_at)->not->toBeNull();

    $this->getJson("/v1/admin/chats/denuncias/{$d->id}")->assertJsonPath('reviewer_name', $revisor->name);

    // Revisarla dos veces no tiene sentido: primero hay que reabrirla.
    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::CERRADO, 'review_note' => 'Otra'])
        ->assertStatus(422);
});

it('una revisada se reabre: queda quién y cuándo, y la revisión anterior no se pierde', function () {
    config(['audit.console' => true]);
    $d = denunciaDeChat();
    $revisor = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs($revisor);
    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::CERRADO, 'review_note' => 'Nada grave.'])
        ->assertOk();

    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::ABIERTO])
        ->assertOk()->assertJsonPath('message', 'Denuncia reabierta.');

    $fila = DB::table('chat_reports')->where('id', $d->id)->first();
    expect((int) $fila->status)->toBe(ChatReport::ABIERTO)
        ->and((int) $fila->reopened_by)->toBe($revisor->getKey())
        ->and($fila->reopened_at)->not->toBeNull()
        ->and($fila->closed_at)->toBeNull()
        ->and($fila->review_note)->toBe('Nada grave.');

    $this->getJson("/v1/admin/chats/denuncias/{$d->id}")->assertJsonPath('reopener_name', $revisor->name);

    $rastro = DB::table('audit.audits_panel')->where('auditable_type', ChatReport::class)
        ->where('auditable_id', $d->id)->where('event', 'reabierta')->first();
    expect($rastro)->not->toBeNull()->and((int) $rastro->user_id)->toBe($revisor->getKey());
});

it('una abierta no se «reabre»', function () {
    $d = denunciaDeChat();
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $this->putJson("/v1/admin/chats/denuncias/{$d->id}", ['state' => ChatReport::ABIERTO])->assertStatus(422);
});
