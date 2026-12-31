<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Services\Conjuntos\DireccionPrincipal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Solo para quien vive en el conjunto y la administración confirmó; y solo lo de su apartamento.
beforeEach(fn () => Queue::fake());

const RUTAS_DEL_VECINO = ['mi-conjunto/paquetes', 'mi-conjunto/comunicados', 'mi-conjunto/zonas', 'mi-conjunto/reservas'];

function zonaDe(Conjunto $c, bool $conAprobacion): int
{
    Sanctum::actingAs($c->dueno);

    return (int) test()->postJson('/v1/conjunto/zonas', [
        'name' => 'Salón '.fake()->unique()->numberBetween(1, 99999), 'opens_at' => '08:00', 'closes_at' => '20:00', 'slot_minutes' => 120,
        'requires_approval' => $conAprobacion,
    ])->assertCreated()->assertJsonPath('data.requires_approval', $conAprobacion)->json('data.id');
}

function enDiasA(int $dias, string $hora): string
{
    return Carbon::now((string) config('app.timezone'))->addDays($dias)->setTimeFromTimeString($hora)->toIso8601String();
}

it('a quien no vive en un conjunto, no está confirmado o ya se mudó no le responde ninguna ruta', function () {
    $c = Conjunto::armar();
    $zona = zonaDe($c, false);
    $afuera = Personas::con(1);
    $sinConfirmar = $c->vecino('1', '101', confirmado: false);
    $seFue = $c->vecino('1', '102');
    $otra = $c->direccion($seFue, '1', '103');
    DB::table('user_addresses')->where('id', $otra->getKey())->update(['complex_id' => null, 'complex_unit_id' => null]);
    app(DireccionPrincipal::class)->poner((int) $seFue->getKey(), (int) $otra->getKey());

    foreach ([$afuera, $sinConfirmar, $seFue] as $persona) {
        Sanctum::actingAs($persona);
        foreach ([...RUTAS_DEL_VECINO, "mi-conjunto/zonas/{$zona}/horas?dia=2027-02-01"] as $ruta) {
            $this->getJson("/v1/{$ruta}")->assertForbidden()->assertJsonPath('reason', 'sin_residencia');
        }
        $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(2, '10:00')])->assertForbidden();
        $this->postJson('/v1/mi-conjunto/reservas/1/cancelar')->assertForbidden();
    }

    Sanctum::actingAs($afuera);
    $this->getJson('/v1/mi-conjunto')->assertOk()->assertJsonPath('residencia', null)->assertJsonPath('modulos', []);
    Sanctum::actingAs($sinConfirmar);
    $this->getJson('/v1/mi-conjunto')->assertOk()->assertJsonPath('residencia.estado', 'pendiente')->assertJsonPath('modulos', []);
});

it('ve los paquetes de su apartamento desde que vive ahí, no los del vecino ni los de quien vivía antes', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('4', '402');
    $c->vecino('4', '403');
    $c->enTurno();
    $suyo = $this->postJson('/v1/conjunto/paquetes', ['tower' => '4', 'apartment' => '402', 'carrier' => 'Servientrega'])->json('id');
    $this->postJson('/v1/conjunto/paquetes', ['tower' => '4', 'apartment' => '403'])->assertCreated();
    $viejo = $this->postJson('/v1/conjunto/paquetes', ['tower' => '4', 'apartment' => '402'])->json('id');
    DB::table('complex_packages')->where('id', $viejo)->update(['received_at' => now()->subYear()]);

    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto')->assertOk()->assertJsonPath('residencia.estado', 'confirmada')
        ->assertJsonPath('residencia.apartamento', '402')->assertJsonPath('paquetes_por_recoger', 1)
        ->assertJsonPath('modulos', ['paquetes', 'cartelera', 'zonas']);
    $this->getJson('/v1/mi-conjunto/paquetes')->assertOk()->assertJsonCount(1, 'en_porteria')
        ->assertJsonPath('en_porteria.0.id', $suyo)->assertJsonCount(0, 'anteriores');

    Sanctum::actingAs($c->celador);
    $this->postJson("/v1/conjunto/paquetes/{$suyo}/entregar", ['delivered_to' => 'Ana'])->assertOk();
    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/paquetes')->assertOk()->assertJsonCount(0, 'en_porteria')->assertJsonPath('anteriores.0.delivered_to', 'Ana');
});

it('lee los comunicados del edificio y de su torre, no los de otra torre, otro conjunto ni los retirados', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('2', '201');
    Sanctum::actingAs($c->dueno);
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Para todos', 'body' => 'x'])->assertCreated();
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Torre 2', 'body' => 'x', 'tower' => '2'])->assertCreated();
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Torre 3', 'body' => 'x', 'tower' => '3'])->assertCreated();
    $otro = Conjunto::armar();
    Sanctum::actingAs($otro->dueno);
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Ajeno', 'body' => 'x'])->assertCreated();

    Sanctum::actingAs($ana);
    $r = $this->getJson('/v1/mi-conjunto/comunicados')->assertOk()->assertJsonMissingPath('data.0.recipients_count');
    expect($r->json('data.*.title'))->toBe(['Torre 2', 'Para todos']);

    Sanctum::actingAs($c->dueno);
    $this->postJson('/v1/conjunto/cartelera/'.$r->json('data.0.id').'/retirar')->assertOk();
    Sanctum::actingAs($ana);
    expect($this->getJson('/v1/mi-conjunto/comunicados')->json('data.*.title'))->toBe(['Para todos']);
});

it('en una zona que se confirma sola queda reservada, y la hora sale ocupada sin decir de quién', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('1', '101');
    $beto = $c->vecino('1', '102');
    $zona = zonaDe($c, false);

    Sanctum::actingAs($ana);
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(2, '10:00')])->assertCreated()
        ->assertJsonPath('status', 'confirmada');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'reserva_confirmada' && $j->vecinos === [(int) $ana->getKey()]);

    Sanctum::actingAs($beto);
    $dia = Carbon::now((string) config('app.timezone'))->addDays(2)->toDateString();
    $horas = $this->getJson("/v1/mi-conjunto/zonas/{$zona}/horas?dia={$dia}")->assertOk()->assertJsonCount(6, 'data')->json('data');
    expect(array_column($horas, 'libre'))->toBe([true, false, true, true, true, true])
        ->and(array_keys($horas[1]))->toBe(['starts_at', 'ends_at', 'libre']);
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(2, '10:00')])->assertStatus(409);
    // Fuera de las franjas, en el pasado o muy lejos: no.
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(2, '11:00')])->assertStatus(422);
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(-1, '10:00')])->assertStatus(422);
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(400, '10:00')])->assertStatus(422);
    $this->getJson('/v1/mi-conjunto/reservas')->assertOk()->assertJsonCount(0, 'data');
});

it('con aprobación espera a la administración; al aprobar una, la otra que pidió la misma hora se rechaza', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('1', '101');
    $beto = $c->vecino('1', '102');
    $zona = zonaDe($c, true);
    $hora = enDiasA(30, '08:00');

    Sanctum::actingAs($ana);
    $deAna = $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => $hora, 'note' => 'Cumpleaños'])
        ->assertCreated()->assertJsonPath('status', 'pendiente')->json('id');
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => $hora])->assertStatus(422);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'reserva_por_aprobar' && $j->vecinos === [(int) $c->dueno->getKey()]);
    Sanctum::actingAs($beto);
    $deBeto = $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => $hora])->assertCreated()->json('id');

    Sanctum::actingAs($c->celador);
    $this->postJson("/v1/conjunto/zonas/reservas/{$deAna}/aprobar")->assertForbidden();
    Sanctum::actingAs(Conjunto::armar()->dueno);
    $this->postJson("/v1/conjunto/zonas/reservas/{$deAna}/aprobar")->assertNotFound();

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/zonas/reservas')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/v1/conjunto/zonas/reservas?estado=pendiente')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.note', 'Cumpleaños');
    $this->postJson("/v1/conjunto/zonas/reservas/{$deAna}/aprobar")->assertOk()->assertJsonPath('status', 'confirmada');
    $this->postJson("/v1/conjunto/zonas/reservas/{$deBeto}/aprobar")->assertStatus(409);
    $this->getJson('/v1/conjunto/zonas/reservas?estado=pendiente')->assertOk()->assertJsonCount(0, 'data');

    Sanctum::actingAs($beto);
    $this->getJson('/v1/mi-conjunto/reservas')->assertOk()->assertJsonPath('data.0.status', 'rechazada')
        ->assertJsonPath('data.0.decision_note', 'Esa hora quedó para otro apartamento.')->assertJsonPath('data.0.cancelable', false);
    expect(ComplexAreaBooking::whereKey($deAna)->value('decided_by'))->toBe((int) $c->dueno->getKey());
});

it('el rechazo lleva su motivo, y un apartamento no cancela lo de otro', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('1', '101');
    $beto = $c->vecino('1', '102');
    $zona = zonaDe($c, true);

    Sanctum::actingAs($ana);
    $ids = array_map(fn ($h) => $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(5, $h)])
        ->assertCreated()->json('id'), ['08:00', '10:00', '12:00', '16:00']);

    Sanctum::actingAs($beto);
    $this->postJson("/v1/mi-conjunto/reservas/{$ids[0]}/cancelar")->assertNotFound();

    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/zonas/reservas/{$ids[0]}/rechazar", ['motivo' => 'Está en obra.'])->assertOk();
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'reserva_rechazada' && str_contains($j->mensaje, 'Está en obra.'));

    Sanctum::actingAs($ana);
    $this->postJson("/v1/mi-conjunto/reservas/{$ids[0]}/cancelar")->assertStatus(409);
    $this->postJson("/v1/mi-conjunto/reservas/{$ids[1]}/cancelar")->assertOk();
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(5, '14:00')])->assertCreated();
});

it('un módulo apagado no responde en la app ni en el panel, y sale del menú; el otro conjunto no se entera', function () {
    $c = Conjunto::armar();
    $otro = Conjunto::armar();
    $ana = $c->vecino('1', '101');
    $central = Personas::con(4);
    Sanctum::actingAs($central);
    $this->getJson("/v1/admin/complexes/{$c->id}/modulos")->assertOk()->assertJsonPath('data.2.enabled', true);
    $this->putJson("/v1/admin/complexes/{$c->id}/modulos", ['module' => 'zonas', 'enabled' => false])->assertOk()
        ->assertJsonPath('data.2.enabled', false);
    $this->putJson("/v1/admin/complexes/{$c->id}/modulos", ['module' => 'inventado', 'enabled' => true])->assertStatus(422);
    $this->putJson('/v1/admin/complexes/999999999/modulos', ['module' => 'zonas', 'enabled' => true])->assertNotFound();
    expect((int) DB::table('complex_modules')->where('complex_id', $c->id)->value('updated_by'))->toBe((int) $central->getKey());

    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto')->assertOk()->assertJsonPath('modulos', ['paquetes', 'cartelera']);
    $this->getJson('/v1/mi-conjunto/zonas')->assertForbidden()->assertJsonPath('reason', 'modulo_apagado');
    $this->getJson('/v1/mi-conjunto/comunicados')->assertOk();

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/zonas')->assertForbidden()->assertJsonPath('reason', 'modulo_apagado');
    $this->getJson('/v1/conjunto/me')->assertOk()->assertJsonMissingPath('permissions.zonas')->assertJsonPath('permissions.cartelera.manage', true);
    $this->putJson("/v1/admin/complexes/{$c->id}/modulos", ['module' => 'zonas', 'enabled' => true])->assertForbidden();

    Sanctum::actingAs($otro->dueno);
    $this->getJson('/v1/conjunto/zonas')->assertOk();
});

it('la zona solo se aparta los días que puso el conjunto, tanto el vecino como la administración', function () {
    $c = Conjunto::armar();
    $zona = zonaDe($c, false);
    $abierto = Carbon::now((string) config('app.timezone'))->addDays(3);
    $datos = ['name' => 'BBQ', 'opens_at' => '08:00', 'closes_at' => '20:00', 'slot_minutes' => 120, 'requires_approval' => false];
    $this->putJson("/v1/conjunto/zonas/{$zona}", ['weekdays' => []] + $datos)->assertStatus(422);
    $this->putJson("/v1/conjunto/zonas/{$zona}", ['weekdays' => [$abierto->isoWeekday()]] + $datos)->assertOk()
        ->assertJsonPath('data.weekdays', [$abierto->isoWeekday()]);
    // Un panel sin actualizar no manda los días: se quedan como estaban.
    $this->putJson("/v1/conjunto/zonas/{$zona}", $datos)->assertOk()->assertJsonPath('data.weekdays', [$abierto->isoWeekday()]);
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '1', 'apartment' => '101', 'starts_at' => enDiasA(4, '08:00'), 'ends_at' => enDiasA(4, '10:00'),
    ])->assertStatus(422)->assertJsonPath('message', 'Esa zona no se reserva ese día de la semana.');

    Sanctum::actingAs($c->vecino('1', '101'));
    $this->getJson("/v1/mi-conjunto/zonas/{$zona}/horas?dia=".$abierto->copy()->addDay()->toDateString())->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/mi-conjunto/zonas/{$zona}/horas?dia=".$abierto->toDateString())->assertOk()->assertJsonCount(6, 'data');
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(4, '08:00')])->assertStatus(422);
    $this->postJson('/v1/mi-conjunto/reservas', ['area_id' => $zona, 'starts_at' => enDiasA(3, '08:00')])->assertCreated();
});
