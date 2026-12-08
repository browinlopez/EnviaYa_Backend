<?php

declare(strict_types=1);

use App\Console\Commands\AnonimizarVisitantes;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el personal del conjunto A no ve ni toca nada del conjunto B', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    $b->vecino('1', '101');
    $b->enTurno();
    $entradaB = $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Solo de B'])
        ->assertCreated()->json('entry_id');
    $solicitudB = $this->postJson('/v1/conjunto/porteria/autorizaciones', ['visitor_name' => 'X', 'tower' => '1', 'apartment' => '101'])
        ->assertCreated()->json('id');
    $celadorB = DB::table('complex_staff')->where('user_id', $b->celador->getKey())->value('id');

    $a->enTurno();
    $this->putJson("/v1/conjunto/porteria/entradas/{$entradaB}/salida")->assertNotFound();
    $this->getJson("/v1/conjunto/porteria/autorizaciones/{$solicitudB}")->assertNotFound();
    $this->getJson('/v1/conjunto/porteria/entradas')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/v1/conjunto/porteria/adentro')->assertOk()->assertJsonCount(0, 'data');

    Sanctum::actingAs($a->dueno);
    $this->getJson("/v1/conjunto/celadores/{$celadorB}/historial")->assertNotFound();
    $this->putJson("/v1/conjunto/celadores/{$celadorB}", ['state' => false])->assertNotFound();
    $this->getJson('/v1/conjunto/residentes')->assertOk()->assertJsonPath('total', 0);
    $this->getJson('/v1/conjunto/me')->assertOk()->assertJsonPath('complex.complex_id', $a->id)
        ->assertJsonPath('stats.entradas_hoy', 0);

    // Un conjunto desactivado cierra la puerta a su personal.
    DB::table('residential_complexes')->where('id', $a->id)->update(['status' => 0]);
    $this->getJson('/v1/conjunto/me')->assertForbidden()->assertJsonPath('reason', 'complex_disabled');
});

it('el administrador crea su celador con rol de conjunto, lo ve en la lista y lo desactiva', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);

    $userId = $this->postJson('/v1/conjunto/celadores', [
        'name' => 'Celador Nuevo', 'email' => 'v3-celador-nuevo@vecipaya.test', 'password' => 'clave-larga-9',
    ])->assertCreated()->json('user_id');

    expect(User::find($userId)->rol)->toBe(6)
        ->and(DB::table('complex_role_memberships')->where('user_id', $userId)->value('complex_id'))->toBe($c->id);

    $fila = collect($this->getJson('/v1/conjunto/celadores')->assertOk()->json('data'))->firstWhere('user_id', $userId);
    expect($fila)->toMatchArray(['name' => 'Celador Nuevo', 'state' => true, 'must_change_password' => true]);

    $this->putJson("/v1/conjunto/celadores/{$fila['id']}", ['state' => false])->assertOk();
    $this->getJson("/v1/conjunto/celadores/{$fila['id']}/historial")->assertOk()->assertJsonPath('data.0.tipo', 'alta');
    expect(DB::table('complex_staff')->where('user_id', $userId)->value('is_active'))->toBeFalse();
});

it('ADR-008 §2: al año se borran nombre, documento y contacto; quedan hora, apartamento y pedidos', function () {
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '2', '202');
    $pedido = Flota::despachado($e);
    $c->enTurno();

    $viejo = $this->postJson('/v1/conjunto/porteria/visitantes', [
        'kind' => 'visitante', 'visitor_name' => 'Ana Vieja', 'visitor_document' => '111', 'visitor_phone' => '300',
        'vehicle_plate' => 'ABC123', 'visitor_company' => 'Familia', 'tower' => '2', 'apartment' => '202',
    ])->assertCreated()->json('entry_id');
    $reciente = $this->postJson('/v1/conjunto/porteria/visitantes', [
        'kind' => 'visitante', 'visitor_name' => 'Ana Reciente', 'visitor_document' => '222',
    ])->assertCreated()->json('entry_id');
    $domi = DB::table('complex_entries')->insertGetId([
        'complex_id' => $c->id, 'kind' => 'courier', 'method' => 'document',
        'courier_id' => Flota::domiId($e->domi), 'created_at' => now()->subYears(2),
    ]);
    DB::table('complex_entry_sales')->insert(['complex_entry_id' => $domi, 'sale_id' => $pedido]);
    $solicitud = DB::table('complex_entry_requests')->insertGetId([
        'complex_id' => $c->id, 'complex_unit_id' => DB::table('complex_entries')->where('id', $viejo)->value('complex_unit_id'),
        'visitor_name' => 'Tío Viejo', 'expires_at' => now()->subYears(2), 'created_at' => now()->subYears(2),
    ]);
    $hace = now()->subDays(366)->startOfSecond();
    DB::table('complex_entries')->where('id', $viejo)->update(['created_at' => $hace, 'exited_at' => $hace->copy()->addHour()]);

    $this->artisan('visitantes:anonimizar', ['--seco' => true])->assertSuccessful();
    expect(DB::table('complex_entries')->where('id', $viejo)->value('visitor_name'))->toBe('Ana Vieja');

    $this->artisan('visitantes:anonimizar')->assertSuccessful();

    $fila = DB::table('complex_entries')->where('id', $viejo)->first();
    expect([$fila->visitor_name, $fila->visitor_document, $fila->visitor_phone, $fila->vehicle_plate])->toBe([null, null, null, null])
        ->and($fila->visitor_company)->toBe('Familia')->and($fila->complex_unit_id)->not->toBeNull()
        ->and(strtotime((string) $fila->created_at))->toBe($hace->getTimestamp())
        ->and(DB::table('complex_entries')->where('id', $reciente)->value('visitor_name'))->toBe('Ana Reciente')
        ->and(DB::table('complex_entry_sales')->where('complex_entry_id', $domi)->value('sale_id'))->toBe($pedido)
        ->and(DB::table('complex_entry_requests')->where('id', $solicitud)->value('visitor_name'))->toBe(AnonimizarVisitantes::SIN_NOMBRE)
        ->and(DB::table('platform_settings')->where('key', 'operacion.ultima_anonimizacion_visitantes')->exists())->toBeTrue();

    $programadas = collect(app(Schedule::class)->events())->map(fn ($ev) => $ev->command)->implode(' ');
    expect($programadas)->toContain('visitantes:anonimizar');
});
