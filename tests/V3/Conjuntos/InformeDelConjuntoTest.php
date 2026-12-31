<?php

declare(strict_types=1);

use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Reportes\InformeDelConjunto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// El informe se proyecta en la asamblea: cifras del periodo y nada que señale a una persona.
beforeEach(fn () => Queue::fake());

it('cuenta lo del periodo y no lleva nombres, apartamentos ni placas', function () {
    $c = Conjunto::armar(['name' => 'Altos de Prueba']);
    foreach (['pqrs', 'mudanzas', 'censo'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    $ana = $c->vecino('1', '987');
    $unidad = (int) DB::table('complex_unit_memberships')->where('user_id', $ana->getKey())->value('complex_unit_id');
    $entrada = ['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'kind' => 'visitor', 'method' => 'manual', 'visitor_name' => 'Fulana Zeta',
        'visitor_document' => '55667788', 'vehicle_plate' => 'QWE456', 'registered_by' => $c->celador->getKey()];
    DB::table('complex_entries')->insert([
        $entrada + ['created_at' => now(), 'updated_at' => now()],
        $entrada + ['created_at' => now()->subDays(90), 'updated_at' => now()->subDays(90)],
    ]);
    $caso = ['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'user_id' => $ana->getKey(), 'type' => 'queja', 'subject' => 'Ruido secreto', 'description' => 'Texto privado'];
    DB::table('complex_cases')->insert($caso + ['code' => 'T-'.$c->id, 'status' => 'resuelto', 'created_at' => now(), 'answered_at' => now()->addHours(2), 'updated_at' => now()]);

    $hoy = CarbonImmutable::today();
    $datos = app(InformeDelConjunto::class)->datos($c->id, $hoy->subDays(29), $hoy);
    expect($datos['porteria']['entradas'])->toBe(1)->and($datos['porteria']['clases']['Visitas'])->toBe(1)
        ->and($datos['pqrs'])->toMatchArray(['total' => 1, 'terminadas' => 1, 'horas' => 2.0])
        ->and($datos['paquetes'])->toBe(['en_porteria' => 0, 'entregado' => 0, 'devuelto' => 0]);

    $html = view('documentos.informe-del-conjunto', ['d' => $datos])->render();
    foreach ([$ana->name, 'Fulana Zeta', '55667788', 'QWE456', '987', 'Ruido secreto', $c->celador->name, $ana->email] as $privado) {
        expect(json_encode($datos).strip_tags($html))->not->toContain((string) $privado);
    }

    Sanctum::actingAs($c->dueno);
    $r = $this->get('/v1/conjunto/reportes/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $r->getContent(), 0, 5))->toBe('%PDF-');
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/reportes/pdf')->assertForbidden();
});

it('lo que el conjunto tiene apagado no sale', function () {
    $c = Conjunto::armar();
    app(ModulosDelConjunto::class)->cambiar($c->id, 'paquetes', false, (int) $c->dueno->getKey());
    $hoy = CarbonImmutable::today();
    $datos = app(InformeDelConjunto::class)->datos($c->id, $hoy, $hoy);
    expect($datos)->toMatchArray(['paquetes' => null, 'pqrs' => null, 'mudanzas' => null, 'censo' => null])->and($datos['zonas'])->toBe([]);
    expect(view('documentos.informe-del-conjunto', ['d' => $datos])->render())->not->toContain('Paquetes recibidos')->not->toContain('Censo');
});
