<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

it('el administrador corrige la ficha del conjunto con los nombres de antes y sube su foto', function () {
    // Sin depender del .env: en la CI no hay R2 configurado.
    config(['filesystems.disks.r2.key' => 'clave', 'filesystems.disks.r2.secret' => 'secreto',
        'filesystems.disks.r2.endpoint' => 'https://r2.test']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn (string $ruta) => 'https://r2.test/'.$ruta);
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);

    $this->putJson('/v1/conjunto/perfil', [
        'name' => 'Torres del Parque', 'nit' => '800111', 'require_authorization' => true, 'horas_alerta_adentro' => 6,
    ])->assertOk()->assertJsonPath('complex.nit', '800111')->assertJsonPath('complex.require_authorization', true)
        ->assertJsonPath('complex.horas_alerta_adentro', 6);

    // Con la autorización exigida, el visitante sin quién lo autorizó no entra.
    $c->enTurno();
    $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Sin permiso'])
        ->assertUnprocessable();

    Sanctum::actingAs($c->dueno);
    $foto = $this->postJson('/v1/conjunto/perfil/foto', ['file' => UploadedFile::fake()->image('fachada.jpg')])
        ->assertOk()->json('photo');
    expect(DB::table('residential_complexes')->where('id', $c->id)->value('photo'))->toBe($foto)
        ->and(DB::table('media_files')->where('entity_type', 'conjuntos')->where('entity_id', $c->id)->value('type'))->toBe('logo');
});

it('el cambio de torres se pide como PQRS y queda en revisión con su radicado', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);

    $this->postJson('/v1/conjunto/perfil/cambio-de-forma', ['towers_count' => 5, 'apartments_per_tower' => 20])
        ->assertUnprocessable();

    $solicitud = $this->postJson('/v1/conjunto/perfil/cambio-de-forma', ['towers_count' => 6, 'apartments_per_tower' => 24])
        ->assertCreated()->json('data');
    expect($solicitud)->toMatchArray(['towers_before' => 5, 'towers_count' => 6, 'estado' => 'en_revision'])
        ->and($solicitud['code'])->not->toBeNull()
        ->and(DB::table('support_requests')->where('code', $solicitud['code'])->value('type'))->toBe('request');

    $this->postJson('/v1/conjunto/perfil/cambio-de-forma', ['towers_count' => 7, 'apartments_per_tower' => 24])->assertStatus(409);
    $this->getJson('/v1/conjunto/perfil/cambio-de-forma')->assertOk()->assertJsonPath('data.id', $solicitud['id']);
});
