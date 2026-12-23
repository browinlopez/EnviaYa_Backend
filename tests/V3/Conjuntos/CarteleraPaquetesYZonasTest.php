<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAreaBooking;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// Cartelera, paquetes y zonas: cada conjunto ve lo suyo y solo avisan a vecinos confirmados.
beforeEach(fn () => Queue::fake());

/** Mañana a esa hora en Bogotá, en ISO: la reserva no puede ser en el pasado. */
function manana(string $hora): string
{
    return Carbon::now('America/Bogota')->addDay()->setTimeFromTimeString($hora)->toIso8601String();
}

it('el administrador publica en la cartelera, le llega solo a los confirmados de la torre y hay tope diario', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('2', '201');
    $c->vecino('2', '202', confirmado: false);
    $c->vecino('3', '301');
    Sanctum::actingAs($c->dueno);

    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Corte de agua', 'body' => 'Mañana de 8 a 12.', 'tower' => 'Torre 2'])
        ->assertCreated()->assertJsonPath('data.recipients_count', 1)->assertJsonPath('data.tower', '2');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->vecinos === [(int) $ana->getKey()] && $j->tipo === 'comunicado_conjunto');

    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Asamblea', 'body' => 'El sábado.'])->assertCreated()
        ->assertJsonPath('data.recipients_count', 2);
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Piscina', 'body' => 'Cerrada.'])->assertCreated();
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Otro', 'body' => 'Más.'])->assertStatus(429);

    $id = $this->getJson('/v1/conjunto/cartelera')->assertOk()->assertJsonCount(3, 'data')->json('data.0.id');
    $this->postJson("/v1/conjunto/cartelera/{$id}/retirar")->assertOk()->assertJsonPath('data.vigente', false);
});

it('el celador no publica en la cartelera ni administra zonas', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->celador);

    $this->getJson('/v1/conjunto/cartelera')->assertForbidden();
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'x', 'body' => 'y'])->assertForbidden();
    $this->postJson('/v1/conjunto/zonas', ['name' => 'BBQ', 'opens_at' => '08:00', 'closes_at' => '20:00', 'slot_minutes' => 120])
        ->assertForbidden();
    $this->getJson('/v1/conjunto/me')->assertOk()
        ->assertJsonPath('permissions.paquetes.manage', true)
        ->assertJsonPath('permissions.zonas.manage', false)
        ->assertJsonMissingPath('permissions.cartelera');
});

it('el celador en turno registra un paquete, avisa al apartamento y lo entrega una sola vez', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('4', '402');

    Sanctum::actingAs($c->celador);
    $this->postJson('/v1/conjunto/paquetes', ['tower' => '4', 'apartment' => '402'])->assertStatus(409);

    $c->enTurno();
    $id = $this->postJson('/v1/conjunto/paquetes', ['tower' => 'T4', 'apartment' => 'Apto 402', 'carrier' => 'Servientrega'])
        ->assertCreated()->assertJsonPath('notified_count', 1)->json('id');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'paquete_en_porteria' && $j->vecinos === [(int) $vecino->getKey()]);

    $this->getJson('/v1/conjunto/paquetes?busca=4 402')->assertOk()
        ->assertJsonPath('en_porteria', 1)->assertJsonPath('data.0.carrier', 'Servientrega')->assertJsonPath('data.0.apartment', '402');

    $this->postJson("/v1/conjunto/paquetes/{$id}/entregar", ['delivered_to' => 'Laura'])->assertOk()->assertJsonPath('status', 'entregado');
    $this->postJson("/v1/conjunto/paquetes/{$id}/entregar", ['delivered_to' => 'Otra'])->assertStatus(409);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'paquete_entregado');
});

it('un paquete para un apartamento sin nadie en la app se registra igual y lo dice', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    $this->postJson('/v1/conjunto/paquetes', ['tower' => '1', 'apartment' => '101'])->assertCreated()
        ->assertJsonPath('notified_count', 0)->assertJsonPath('message', fn ($m) => str_contains($m, 'citófono'));
    Queue::assertNotPushed(AvisarAlConjunto::class);
});

it('un conjunto no ve ni entrega paquetes, comunicados ni reservas de otro', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    $a->enTurno();
    $paquete = $this->postJson('/v1/conjunto/paquetes', ['tower' => '1', 'apartment' => '101'])->json('id');
    Sanctum::actingAs($a->dueno);
    $comunicado = $this->postJson('/v1/conjunto/cartelera', ['title' => 'A', 'body' => 'Solo A'])->json('data.id');
    $zona = $this->postJson('/v1/conjunto/zonas', ['name' => 'Salón', 'opens_at' => '08:00', 'closes_at' => '22:00', 'slot_minutes' => 240])
        ->json('data.id');
    $reserva = $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '1', 'apartment' => '101', 'starts_at' => manana('10:00'), 'ends_at' => manana('12:00'),
    ])->assertCreated()->json('id');

    Sanctum::actingAs($b->dueno);
    $this->getJson('/v1/conjunto/paquetes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/v1/conjunto/cartelera')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/v1/conjunto/zonas/reservas?hasta='.now()->addDays(3)->toDateString())->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/v1/conjunto/paquetes/{$paquete}/entregar", ['delivered_to' => 'x'])->assertNotFound();
    $this->postJson("/v1/conjunto/cartelera/{$comunicado}/retirar")->assertNotFound();
    $this->postJson("/v1/conjunto/zonas/reservas/{$reserva}/cancelar")->assertNotFound();
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '1', 'apartment' => '101', 'starts_at' => manana('14:00'), 'ends_at' => manana('15:00'),
    ])->assertStatus(422);
});

it('dos reservas a la misma hora chocan, también directo en la base', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('2', '201');
    Sanctum::actingAs($c->dueno);
    $zona = $this->postJson('/v1/conjunto/zonas', ['name' => 'BBQ', 'opens_at' => '08:00', 'closes_at' => '20:00', 'slot_minutes' => 180])
        ->assertCreated()->json('data.id');
    $this->postJson('/v1/conjunto/zonas', ['name' => 'bbq', 'opens_at' => '08:00', 'closes_at' => '20:00', 'slot_minutes' => 60])
        ->assertStatus(422);

    $id = $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '2', 'apartment' => '201', 'starts_at' => manana('10:00'), 'ends_at' => manana('12:00'),
    ])->assertCreated()->json('id');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'reserva_confirmada' && $j->vecinos === [(int) $vecino->getKey()]);

    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '3', 'apartment' => '301', 'starts_at' => manana('11:00'), 'ends_at' => manana('13:00'),
    ])->assertStatus(409);
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '3', 'apartment' => '301', 'starts_at' => manana('19:00'), 'ends_at' => manana('21:00'),
    ])->assertStatus(422);
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '3', 'apartment' => '301', 'starts_at' => manana('08:00'), 'ends_at' => manana('12:00'),
    ])->assertStatus(422);

    $reserva = ComplexAreaBooking::findOrFail($id);
    expect(fn () => DB::transaction(fn () => DB::table('complex_area_bookings')->insert([
        'complex_area_id' => $zona, 'complex_id' => $c->id, 'complex_unit_id' => $reserva->complex_unit_id,
        'starts_at' => $reserva->starts_at->copy()->addMinutes(30), 'ends_at' => $reserva->ends_at->copy()->addHour(),
        'status' => 'confirmada',
    ])))->toThrow(QueryException::class);

    $this->postJson("/v1/conjunto/zonas/reservas/{$id}/cancelar")->assertOk()->assertJsonPath('status', 'cancelada');
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '3', 'apartment' => '301', 'starts_at' => manana('11:00'), 'ends_at' => manana('13:00'),
    ])->assertCreated();
});

it('el celador ve solo las reservas de hoy', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $zona = $this->postJson('/v1/conjunto/zonas', ['name' => 'Cancha', 'opens_at' => '06:00', 'closes_at' => '22:00', 'slot_minutes' => 120])
        ->json('data.id');
    $this->postJson('/v1/conjunto/zonas/reservas', [
        'area_id' => $zona, 'tower' => '1', 'apartment' => '101', 'starts_at' => manana('10:00'), 'ends_at' => manana('11:00'),
    ])->assertCreated();
    $this->getJson('/v1/conjunto/zonas/reservas')->assertOk()->assertJsonCount(1, 'data');

    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/zonas/reservas?hasta='.now()->addDays(5)->toDateString())->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/v1/conjunto/zonas')->assertForbidden();
});
