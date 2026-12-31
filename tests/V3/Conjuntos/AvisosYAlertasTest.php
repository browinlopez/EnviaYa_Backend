<?php

declare(strict_types=1);

use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

afterEach(fn () => Carbon::setTestNow());

function alReloj(string $hora): void
{
    Carbon::setTestNow(Carbon::parse($hora, 'America/Bogota'));
}

function cuantosAvisos(object $quien, string $tipo): int
{
    return DB::table('notifications')->where('user_id', $quien->getKey())->where('type', $tipo)->count();
}

function programaAviso(array $cambios = [])
{
    return test()->postJson('/v1/conjunto/cartelera/programados', $cambios + [
        'title' => 'Corte de agua', 'body' => 'Mañana no hay agua.', 'frequency' => 'una_vez', 'date' => '2027-01-31', 'time' => '10:00',
    ]);
}

function censado(Conjunto $c, object $vecino, string $tenencia): void
{
    $unidad = Conjunto::residencias($vecino)[0]['unidad'];
    DB::table('complex_censuses')->insert(['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'tenure' => $tenencia, 'status' => 'revisado']);
}

it('la app recibe todos los módulos y dice cuáles no tiene el conjunto', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->vecino('3', '301'));
    $r = $this->getJson('/v1/mi-conjunto')->assertOk()->assertJsonCount(count(ModulosDelConjunto::CATALOGO), 'catalogo');
    $estado = collect($r->json('catalogo'))->pluck('enabled', 'module');
    expect($estado['paquetes'])->toBeTrue()->and($estado['mudanzas'])->toBeFalse()->and($estado['cartera'])->toBeFalse()
        ->and($r->json('catalogo.0'))->not->toHaveKey('locked');
    $this->getJson('/v1/mi-conjunto/mudanzas')->assertForbidden()->assertJsonPath('message', 'Este módulo no lo tiene habilitado tu conjunto.');
});

it('un aviso de una vez se publica a su hora y no se repite', function () {
    alReloj('2027-01-30 09:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    Sanctum::actingAs($c->dueno);
    programaAviso()->assertCreated()->assertJsonPath('data.status', 'activo');

    alReloj('2027-01-31 09:55');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'comunicado_conjunto'))->toBe(0);

    alReloj('2027-01-31 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'comunicado_conjunto'))->toBe(1);
    $this->getJson('/v1/conjunto/cartelera/programados')->assertJsonPath('data.0.status', 'terminado');
});

it('el mensual del 31 sale el último día en los meses cortos y vuelve al 31', function () {
    alReloj('2027-01-30 09:00');
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    programaAviso(['frequency' => 'mensual', 'ends_on' => '2027-04-15'])->assertCreated();
    $proximo = fn () => Carbon::parse(test()->getJson('/v1/conjunto/cartelera/programados')->json('data.0.next_at'))
        ->setTimezone('America/Bogota')->format('Y-m-d H:i');

    foreach (['2027-01-31' => '2027-02-28 10:00', '2027-02-28' => '2027-03-31 10:00'] as $hoy => $sigue) {
        alReloj("{$hoy} 10:01");
        $this->artisan('conjuntos:avisos')->assertSuccessful();
        expect($proximo())->toBe($sigue);
    }
    alReloj('2027-03-31 10:01');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    $this->getJson('/v1/conjunto/cartelera/programados')->assertJsonPath('data.0.status', 'terminado');
    expect(DB::table('complex_announcements')->where('complex_id', $c->id)->count())->toBe(3);
});

it('en pausa no sale, y al reanudar no manda lo atrasado', function () {
    alReloj('2027-01-30 09:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    Sanctum::actingAs($c->dueno);
    $id = programaAviso(['frequency' => 'semanal'])->json('data.id');
    $this->postJson("/v1/conjunto/cartelera/programados/{$id}/pausar")->assertOk();
    alReloj('2027-02-09 12:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    $this->postJson("/v1/conjunto/cartelera/programados/{$id}/reanudar")->assertOk();
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'comunicado_conjunto'))->toBe(0);
    alReloj('2027-02-14 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'comunicado_conjunto'))->toBe(1);
});

it('con la cartelera apagada varios días, al prenderla no sale lo viejo', function () {
    alReloj('2027-01-30 09:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    Sanctum::actingAs($c->dueno);
    programaAviso()->assertCreated();
    app(ModulosDelConjunto::class)->cambiar($c->id, ModulosDelConjunto::CARTELERA, false, (int) $c->dueno->getKey());
    alReloj('2027-02-05 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    app(ModulosDelConjunto::class)->cambiar($c->id, ModulosDelConjunto::CARTELERA, true, (int) $c->dueno->getKey());
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'comunicado_conjunto'))->toBe(0);
});

it('si ya se llegó al tope de comunicados, se corre un día', function () {
    alReloj('2027-01-31 09:00');
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    programaAviso()->assertCreated();
    while ($this->postJson('/v1/conjunto/cartelera', ['title' => 'Uno', 'body' => 'Más'])->status() === 201) {
        // Hasta llenar el tope del día.
    }
    $antes = DB::table('complex_announcements')->where('complex_id', $c->id)->count();
    alReloj('2027-01-31 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(DB::table('complex_announcements')->where('complex_id', $c->id)->count())->toBe($antes);
    alReloj('2027-02-01 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(DB::table('complex_announcements')->where('complex_id', $c->id)->count())->toBe($antes + 1);
});

it('lo de propietarios solo les llega y solo lo leen los propietarios', function () {
    $c = Conjunto::armar();
    [$dueno, $inquilino, $sinCenso] = [$c->vecino('3', '301'), $c->vecino('3', '302'), $c->vecino('3', '303')];
    censado($c, $dueno, 'propietario');
    censado($c, $inquilino, 'arrendatario');
    Sanctum::actingAs($c->dueno);
    $this->postJson('/v1/conjunto/cartelera', ['title' => 'Asamblea', 'body' => 'Los esperamos', 'audience' => 'propietarios'])
        ->assertCreated()->assertJsonPath('data.recipients_count', 1);
    foreach ([[$dueno, 1], [$inquilino, 0], [$sinCenso, 0]] as [$quien, $cuantos]) {
        expect(cuantosAvisos($quien, 'comunicado_conjunto'))->toBe($cuantos);
        Sanctum::actingAs($quien);
        $this->getJson('/v1/mi-conjunto/comunicados')->assertOk()->assertJsonCount($cuantos, 'data');
    }
});

it('recuerda el paquete a los días que puso el conjunto, una sola vez y en su horario', function () {
    alReloj('2027-01-10 15:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $unidad = Conjunto::residencias($ana)[0]['unidad'];
    DB::table('complex_unit_memberships')->where('user_id', $ana->getKey())->update(['started_at' => now()->subYear()]);
    DB::table('complex_packages')->insert(['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'status' => 'en_porteria', 'received_at' => now()]);
    // Quien llegó después no se entera del paquete de la familia anterior.
    $nuevo = $c->vecino('3', '301');
    DB::table('complex_unit_memberships')->where('user_id', $nuevo->getKey())->update(['started_at' => now()->addDay()]);
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/configuracion/alertas/paquete', ['is_on' => true, 'numbers' => [2, 5], 'sends_at' => '11:00'])->assertOk();

    foreach (['2027-01-11 12:00' => 0, '2027-01-12 10:55' => 0, '2027-01-12 11:00' => 1, '2027-01-12 11:05' => 1, '2027-01-13 11:00' => 1,
        '2027-01-15 07:00' => 1, '2027-01-15 21:00' => 1, '2027-01-15 11:00' => 2] as $hora => $van) {
        alReloj($hora);
        $this->artisan('conjuntos:avisos')->assertSuccessful();
        expect(cuantosAvisos($ana, 'paquete_esperando'))->toBe($van, $hora);
    }
    expect(cuantosAvisos($nuevo, 'paquete_esperando'))->toBe(0);
});

it('apagada no sale, y sin el módulo ni se ofrece ni se envía', function () {
    alReloj('2027-01-10 15:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    DB::table('complex_packages')->insert(['complex_id' => $c->id, 'complex_unit_id' => Conjunto::residencias($ana)[0]['unidad'], 'status' => 'en_porteria', 'received_at' => now()->addMinute()]);
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/configuracion/alertas/paquete', ['is_on' => false, 'numbers' => [3], 'sends_at' => '09:00'])->assertOk();
    alReloj('2027-01-13 10:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'paquete_esperando'))->toBe(0);

    $claves = collect($this->getJson('/v1/conjunto/configuracion')->assertOk()->json('data.alertas'))->pluck('alert');
    expect($claves)->toContain('paquete')->not->toContain('mudanza')->not->toContain('llamado');
    $this->putJson('/v1/conjunto/configuracion/alertas/mudanza', ['is_on' => true, 'numbers' => [1], 'sends_at' => '09:00'])->assertStatus(422);
});

it('recuerda la reserva y la mudanza confirmadas, y el caso sin responder', function () {
    alReloj('2027-01-10 15:00');
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $unidad = Conjunto::residencias($ana)[0]['unidad'];
    foreach ([ModulosDelConjunto::MUDANZAS, ModulosDelConjunto::PQRS] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    alReloj('2027-01-10 15:01');
    $zona = DB::table('complex_areas')->insertGetId(['complex_id' => $c->id, 'name' => 'el salón social', 'created_at' => now(), 'updated_at' => now()]);
    $turno = ['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'starts_at' => Carbon::parse('2027-01-15 14:00', 'America/Bogota'),
        'ends_at' => Carbon::parse('2027-01-15 16:00', 'America/Bogota'), 'created_at' => now(), 'updated_at' => now()];
    DB::table('complex_area_bookings')->insert(['complex_area_id' => $zona, 'status' => 'confirmada'] + $turno);
    DB::table('complex_moves')->insert(['direction' => 'salida', 'status' => 'pendiente'] + $turno);
    DB::table('complex_cases')->insert(['complex_id' => $c->id, 'complex_unit_id' => $unidad, 'user_id' => $ana->getKey(), 'code' => 'ADM-X', 'type' => 'queja',
        'subject' => 'Ruido', 'description' => 'Mucho', 'status' => 'recibido', 'created_at' => now(), 'updated_at' => now()]);

    alReloj('2027-01-14 09:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($ana, 'reserva_proxima'))->toBe(1)->and(cuantosAvisos($ana, 'mudanza_proxima'))->toBe(0)
        ->and(DB::table('notifications')->where('user_id', $ana->getKey())->where('type', 'reserva_proxima')->value('message'))->toContain('mañana a las 2:00 p. m.');
    alReloj('2027-01-15 09:00');
    $this->artisan('conjuntos:avisos')->assertSuccessful();
    expect(cuantosAvisos($c->dueno, 'caso_sin_responder'))->toBe(1)->and(cuantosAvisos($c->celador, 'caso_sin_responder'))->toBe(0);
});

it('no deja programar ni alertar por fuera del horario, ni dejar una alerta por fuera', function () {
    alReloj('2027-01-30 09:00');
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    programaAviso(['time' => '22:00'])->assertStatus(422);
    programaAviso(['date' => '2027-01-29'])->assertStatus(422);
    $this->putJson('/v1/conjunto/configuracion/alertas/paquete', ['is_on' => true, 'numbers' => [3], 'sends_at' => '06:00'])->assertStatus(422);
    $horario = ['sends_from' => '10:00', 'sends_until' => '18:00', 'vehicle_alert_hours' => 3, 'vehicle_alert_from' => '17:30'];
    $this->putJson('/v1/conjunto/configuracion/horario', $horario)->assertStatus(422);
    $this->putJson('/v1/conjunto/configuracion/horario', ['sends_from' => '07:00'] + $horario)->assertOk()->assertJsonPath('data.horario.sends_from', '07:00');
});

it('la alarma de vehículos usa las horas del conjunto', function () {
    alReloj('2027-01-10 10:00');
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/configuracion/horario', ['sends_from' => '08:00', 'sends_until' => '20:00', 'vehicle_alert_hours' => 1, 'vehicle_alert_from' => '10:00'])->assertOk();
    $c->enTurno();
    $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Marta', 'tower' => '3', 'apartment' => '301', 'vehicle_plate' => 'ABC123'])->assertCreated();
    alReloj('2027-01-10 11:00');
    $this->artisan('porteria:vehiculos-sin-salir')->assertSuccessful();
    expect(cuantosAvisos($c->dueno, 'vehiculo_sin_salir'))->toBe(1);
});

it('ni el celador ni otro conjunto tocan lo programado', function () {
    alReloj('2027-01-30 09:00');
    [$c, $otro] = [Conjunto::armar(), Conjunto::armar()];
    Sanctum::actingAs($c->dueno);
    $id = programaAviso()->json('data.id');
    Sanctum::actingAs($otro->dueno);
    $this->postJson("/v1/conjunto/cartelera/programados/{$id}/cancelar")->assertNotFound();
    $this->getJson('/v1/conjunto/cartelera/programados')->assertJsonCount(0, 'data');
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/cartelera/programados')->assertForbidden();
    $this->getJson('/v1/conjunto/configuracion')->assertForbidden();
});
