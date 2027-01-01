<?php

declare(strict_types=1);

use App\Models\Operacion\Pqrs;
use App\Services\Ajustes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function casoNuevo(): int
{
    return (int) test()->postJson('/v1/admin/pqrs', [
        'type' => 'queja', 'channel' => 'llamada', 'priority' => 'media', 'subject' => 'x', 'description' => 'y',
    ])->assertCreated()->json('id');
}

function resueltoHace(int $dias): int
{
    $id = casoNuevo();
    test()->putJson("/v1/admin/pqrs/{$id}", ['state' => 2, 'resolution' => 'Se devolvió el domicilio.'])->assertOk();
    DB::table('support_requests')->where('id', $id)->update(['resolved_at' => now()->subDays($dias)]);

    return $id;
}

it('asignar un responsable a un caso nuevo lo pasa solo a «En gestión»', function () {
    Sanctum::actingAs($gestor = Personas::con(4, ['area' => 'calidad']));
    $id = casoNuevo();

    $this->putJson("/v1/admin/pqrs/{$id}", ['priority' => 'alta'])->assertOk();
    $this->getJson("/v1/admin/pqrs/{$id}")->assertJsonPath('state', Pqrs::ABIERTO);

    $this->putJson("/v1/admin/pqrs/{$id}", ['assigned_to' => $gestor->getKey()])->assertOk();
    $this->getJson("/v1/admin/pqrs/{$id}")->assertJsonPath('state', Pqrs::EN_GESTION);
});

it('el primer seguimiento de un caso nuevo lo pasa solo a «En gestión», y no mueve uno resuelto', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));
    $id = casoNuevo();

    $this->postJson("/v1/admin/pqrs/{$id}/notes", ['note' => 'Llamé y no contestó'])->assertCreated();
    $this->getJson("/v1/admin/pqrs/{$id}")->assertJsonPath('state', Pqrs::EN_GESTION);

    $resuelto = resueltoHace(0);
    $this->postJson("/v1/admin/pqrs/{$resuelto}/notes", ['note' => 'El cliente dio las gracias'])->assertCreated();
    $this->getJson("/v1/admin/pqrs/{$resuelto}")->assertJsonPath('state', Pqrs::RESUELTO);
});

it('un caso resuelto se cierra solo a los 5 días y lo deja dicho en el seguimiento', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));
    $viejo = resueltoHace(5);
    $reciente = resueltoHace(4);

    $this->artisan('pqrs:cerrar-resueltos')->assertSuccessful();

    expect(DB::table('support_requests')->where('id', $viejo)->value('status'))->toBe(Pqrs::CERRADO)
        ->and(DB::table('support_requests')->where('id', $reciente)->value('status'))->toBe(Pqrs::RESUELTO);
    $this->getJson("/v1/admin/pqrs/{$viejo}")->assertJsonPath('notes.0.note', 'Se cerró sola: 5 días sin respuesta del cliente.')
        ->assertJsonPath('notes.0.author', null);
});

it('si le escribieron seguimiento después de resolverlo, no se cierra solo', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));
    $id = resueltoHace(10);
    DB::table('support_request_notes')->insert([
        'support_request_id' => $id, 'note' => 'El cliente volvió a escribir: sigue sin llegarle',
        'is_internal' => true, 'created_at' => now()->subDays(8),
    ]);

    $this->artisan('pqrs:cerrar-resueltos')->assertSuccessful();

    expect(DB::table('support_requests')->where('id', $id)->value('status'))->toBe(Pqrs::RESUELTO);
});

it('los días para cerrarlo salen de Ajustes', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));
    expect(Ajustes::valor('soporte.dias_para_cerrar_pqrs'))->toBe(5);
    Ajustes::guardar(['soporte.dias_para_cerrar_pqrs' => 2], null);
    $id = resueltoHace(2);

    $this->artisan('pqrs:cerrar-resueltos')->assertSuccessful();

    expect(DB::table('support_requests')->where('id', $id)->value('status'))->toBe(Pqrs::CERRADO);
    $this->getJson("/v1/admin/pqrs/{$id}")->assertJsonPath('notes.0.note', 'Se cerró sola: 2 días sin respuesta del cliente.');
});

it('el cierre de los casos resueltos está programado todos los días', function () {
    $tarea = collect(app(Schedule::class)->events())->first(fn ($t) => str_contains((string) $t->command, 'pqrs:cerrar-resueltos'));

    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBe('5 7 * * *');
});
