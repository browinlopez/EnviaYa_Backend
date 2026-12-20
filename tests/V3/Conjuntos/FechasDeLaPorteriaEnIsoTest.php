<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// PostgreSQL entrega «… 11:22:52-05» y el navegador no lo lee: el panel decía «Invalid Date».
const ISO_CON_ZONA = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';

it('la portería, el libro, el resumen y los celadores entregan las horas en ISO 8601', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    $turno = $this->getJson('/v1/conjunto/turno')->assertOk()->json('data');
    expect($turno['started_at'])->toMatch(ISO_CON_ZONA)->and($turno['ended_at'])->toBeNull();

    $id = $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Pedro'])
        ->assertCreated()->json('entry_id');

    expect($this->getJson('/v1/conjunto/porteria/adentro')->assertOk()->json('data.0.created_at'))->toMatch(ISO_CON_ZONA);

    $this->putJson("/v1/conjunto/porteria/entradas/{$id}/salida")->assertOk();
    expect($this->putJson("/v1/conjunto/porteria/entradas/{$id}/salida")->assertStatus(409)->json('exited_at'))
        ->toMatch(ISO_CON_ZONA);

    $fila = $this->getJson('/v1/conjunto/porteria/entradas')->assertOk()->json('data.0');
    expect($fila['created_at'])->toMatch(ISO_CON_ZONA)->and($fila['exited_at'])->toMatch(ISO_CON_ZONA);

    $cerrado = $this->postJson('/v1/conjunto/turno/terminar')->assertOk()->json('data');
    expect($cerrado['ended_at'])->toMatch(ISO_CON_ZONA);

    Sanctum::actingAs($c->dueno);
    $ultima = $this->getJson('/v1/conjunto/resumen')->assertOk()->json('ultimas.0');
    expect($ultima['created_at'])->toMatch(ISO_CON_ZONA)->and($ultima['exited_at'])->toMatch(ISO_CON_ZONA);

    expect($this->getJson('/v1/conjunto/turnos')->assertOk()->json('data.0.started_at'))->toMatch(ISO_CON_ZONA);

    $celador = $this->getJson('/v1/conjunto/celadores')->assertOk()->json('data.0');
    expect($celador['ultimo_turno'])->toMatch(ISO_CON_ZONA)
        ->and($celador['ultima_entrada'])->toMatch(ISO_CON_ZONA)
        ->and($celador['en_turno_desde'])->toBeNull();

    $staffId = $celador['id'];
    $eventos = $this->getJson("/v1/conjunto/celadores/{$staffId}/historial")->assertOk()->json('data');
    expect($eventos)->not->toBeEmpty();
    foreach ($eventos as $evento) {
        expect($evento['fecha'])->toMatch(ISO_CON_ZONA);
    }
});

it('el instante no cambia: la hora en ISO es la misma que guardó la base', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    $turno = $this->getJson('/v1/conjunto/turno')->assertOk()->json('data');
    $guardado = DB::table('complex_shifts')->where('id', $turno['id'])->value('started_at');

    expect(strtotime($turno['started_at']))->toBe(strtotime((string) $guardado));
});
