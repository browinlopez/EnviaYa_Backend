<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

beforeEach(fn () => config(['audit.console' => true]));

it('el PQRS guarda quién lo tomó, lo movió y lo resolvió, y la ficha lo muestra', function () {
    $gestor = Personas::con(4, ['area' => 'calidad']);
    Sanctum::actingAs($gestor);
    $id = (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'queja', 'channel' => 'llamada', 'priority' => 'media', 'subject' => 'x', 'description' => 'y',
    ])->assertCreated()->json('id');

    $this->putJson("/v1/admin/pqrs/{$id}", ['assigned_to' => $gestor->getKey(), 'state' => 1])->assertOk();
    $this->putJson("/v1/admin/pqrs/{$id}", ['state' => 2, 'resolution' => 'Se devolvió el domicilio.'])->assertOk();

    $historia = collect($this->getJson("/v1/admin/pqrs/{$id}/historial")->assertOk()->json('data'));

    expect($historia)->toHaveCount(2)
        ->and($historia->pluck('user_name')->unique()->all())->toBe([$gestor->name]);

    $toma = collect($historia->last()['cambios'])->keyBy('campo');
    expect($toma['assigned_to']['despues'])->toBe($gestor->name)
        ->and($toma['status']['antes'])->toBe(0)->and($toma['status']['despues'])->toBe(1);

    $cierre = collect($historia->first()['cambios'])->keyBy('campo');
    expect($cierre['resolution']['despues'])->toBe('Se devolvió el domicilio.');
});

it('el historial del PQRS pide el módulo pqrs', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));
    $id = (int) $this->postJson('/v1/admin/pqrs', [
        'type' => 'queja', 'channel' => 'llamada', 'priority' => 'media', 'subject' => 'x', 'description' => 'y',
    ])->json('id');

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $this->getJson("/v1/admin/pqrs/{$id}/historial")->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->getJson("/v1/admin/pqrs/{$id}/historial")->assertOk();
});

it('la solicitud de la web guarda quién la atendió y su área la ve', function () {
    $id = (int) DB::table('landing_requests')->insertGetId([
        'code' => 'SOL-'.uniqid(), 'type' => 'deletion', 'name' => 'Vecina', 'contact' => '301 555 0009',
        'status' => 0, 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $gestor = Personas::con(4, ['area' => 'calidad']);
    Sanctum::actingAs($gestor);

    $this->putJson("/v1/admin/solicitudes/{$id}", ['state' => 1, 'assigned_to' => $gestor->getKey()])->assertOk();

    $historia = $this->getJson("/v1/admin/solicitudes/{$id}/historial")->assertOk()->json('data');
    expect($historia)->toHaveCount(1)->and($historia[0]['user_name'])->toBe($gestor->name);

    // Comercial no atiende eliminaciones de cuenta: tampoco ve su historia.
    Sanctum::actingAs(Personas::con(4, ['area' => 'comercial']));
    $this->getJson("/v1/admin/solicitudes/{$id}/historial")->assertForbidden();
});
