<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// Mediodía fijo: el enlace vale por un día y ninguna prueba puede cruzar la medianoche.
beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-12-28 12:00', 'America/Bogota')));
afterEach(fn () => Carbon::setTestNow());

/** @return array{id: int, codigo: string} */
function invitarVisita(User $vecino, string $dia = '2026-12-28', ?string $titulo = null): array
{
    Sanctum::actingAs($vecino);
    $i = test()->postJson('/v1/porteria/invitaciones', [
        'unit_id' => Conjunto::residencias($vecino)[0]['unidad'], 'visit_date' => $dia, 'title' => $titulo,
    ])->assertCreated()->json('invitacion');
    expect($i['url'])->toStartWith('https://vecipaya.com/visita#');

    return ['id' => $i['id'], 'codigo' => explode('#', $i['url'])[1]];
}

function registrarVisita(string $codigo, array $cambios = [])
{
    return test()->postJson('/v1/visitas-free/registrar', $cambios + [
        'codigo' => $codigo, 'nombre' => 'Marta Ruiz', 'documento' => '1.045.678', 'telefono' => '300 123 4567',
        'vehiculo' => 'carro', 'placa' => 'abc-123', 'consentimiento' => true, 'politica_version' => '2026-12-29',
    ]);
}

it('del enlace a la puerta: se registra, la portería la halla por cédula y entra autorizada', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $i = invitarVisita($ana, titulo: 'Cumpleaños');

    $vista = $this->postJson('/v1/visitas-free/consultar', ['codigo' => $i['codigo']])->assertOk()
        ->assertJsonPath('torre', '3')->assertJsonPath('apartamento', '301')->assertJsonPath('fecha', '2026-12-28');
    expect(json_encode($vista->json()))->not->toContain($ana->name);
    registrarVisita($i['codigo'])->assertCreated();

    $c->enTurno();
    $invitado = $this->postJson('/v1/conjunto/porteria/invitados', ['document' => '1045678'])->assertOk()
        ->assertJsonCount(1, 'data')->json('data.0');
    expect($invitado)->toMatchArray(['name' => 'Marta Ruiz', 'plate' => 'ABC123', 'tower' => '3', 'apartment' => '301',
        'authorized_by' => $ana->name, 'inside' => false, 'phone' => '••••4567']);

    // Lo que mande el panel no cambia el apartamento ni el nombre.
    $entrada = $this->postJson('/v1/conjunto/porteria/visitantes', [
        'registration_id' => $invitado['registration_id'], 'kind' => 'visitante', 'visitor_name' => 'Otro', 'tower' => '9', 'apartment' => '901',
    ])->assertCreated()->json('entry_id');
    $fila = DB::table('complex_entries')->where('id', $entrada)->first();
    expect($fila->visitor_name)->toBe('Marta Ruiz')->and($fila->vehicle_plate)->toBe('ABC123')
        ->and((int) $fila->complex_unit_id)->toBe(Conjunto::residencias($ana)[0]['unidad'])
        ->and($fila->authorized_by)->toContain($ana->name);
    expect(DB::table('notifications')->where('user_id', $ana->getKey())->where('type', 'visita_llego')->count())->toBe(1);

    $datos = ['registration_id' => $invitado['registration_id'], 'kind' => 'visitante'];
    $this->postJson('/v1/conjunto/porteria/visitantes', $datos)->assertStatus(409);
    registrarVisita($i['codigo'], ['placa' => 'zzz999'])->assertStatus(409)->assertJsonPath('reason', 'ya_entro');
    // Salió por hielo: puede volver a entrar ese mismo día.
    Carbon::setTestNow(now()->addMinutes(5));
    $this->putJson("/v1/conjunto/porteria/entradas/{$entrada}/salida")->assertOk();
    $this->postJson('/v1/conjunto/porteria/visitantes', $datos)->assertCreated();

    Sanctum::actingAs($ana);
    $mes = $this->getJson('/v1/porteria/invitaciones?mes=2026-12')->assertOk()->assertJsonPath('dias', ['2026-12-28']);
    expect($mes->json('data.0.people.0'))->toMatchArray(['name' => 'Marta Ruiz', 'status' => 'adentro'])
        ->and($mes->json('data.0.people.0'))->not->toHaveKeys(['document', 'phone', 'plate']);
});

it('sin confirmar no invita, y nadie invita al apartamento de otro', function () {
    $c = Conjunto::armar();
    $sin = $c->vecino('1', '101', confirmado: false);
    $ana = $c->vecino('3', '301');

    foreach ([[$sin, $sin], [$ana, $c->vecino('2', '202')]] as [$quien, $de]) {
        Sanctum::actingAs($quien);
        $this->postJson('/v1/porteria/invitaciones', [
            'unit_id' => Conjunto::residencias($de)[0]['unidad'], 'visit_date' => '2026-12-28',
        ])->assertUnprocessable();
    }
    Sanctum::actingAs($sin);
    $this->getJson('/v1/porteria/invitaciones')->assertOk()->assertJsonPath('apartamentos', []);
    Sanctum::actingAs($ana);
    foreach (['2026-12-27', '2027-04-01'] as $dia) {
        $this->postJson('/v1/porteria/invitaciones', ['unit_id' => Conjunto::residencias($ana)[0]['unidad'], 'visit_date' => $dia])
            ->assertUnprocessable()->assertJsonValidationErrors('visit_date');
    }
});

it('un enlace vencido, anulado, inventado o de quien ya no vive ahí no sirve', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $i = invitarVisita($ana);
    registrarVisita('inventado')->assertNotFound()->assertJsonPath('reason', 'no_existe');

    $otra = invitarVisita($ana);
    Sanctum::actingAs($c->vecino('2', '202'));
    $this->postJson("/v1/porteria/invitaciones/{$otra['id']}/anular")->assertNotFound();
    expect($this->getJson('/v1/porteria/invitaciones')->json('data'))->toBe([]);
    Sanctum::actingAs($ana);
    $this->postJson("/v1/porteria/invitaciones/{$otra['id']}/anular")->assertOk();
    registrarVisita($otra['codigo'])->assertStatus(410)->assertJsonPath('reason', 'anulado');

    registrarVisita($i['codigo'])->assertCreated();
    DB::table('complex_unit_memberships')->where('user_id', $ana->getKey())->update(['ended_at' => now()]);
    registrarVisita($i['codigo'])->assertStatus(410)->assertJsonPath('reason', 'anulado');
    $c->enTurno();
    $this->postJson('/v1/conjunto/porteria/invitados', ['document' => '1045678'])->assertOk()->assertJsonPath('data', []);

    Carbon::setTestNow(now()->addDay());
    registrarVisita($i['codigo'])->assertStatus(410)->assertJsonPath('reason', 'vencido');
});

it('la cédula solo se halla en su conjunto y en su día, y sin turno no se busca', function () {
    $c = Conjunto::armar();
    registrarVisita(invitarVisita($c->vecino('3', '301'), '2026-12-29')['codigo'])->assertCreated();
    $id = (int) DB::table('complex_visit_registrations')->max('id');
    $buscar = fn () => $this->postJson('/v1/conjunto/porteria/invitados', ['document' => '1045678']);

    Sanctum::actingAs($c->celador);
    expect($buscar()->status())->not->toBe(200);
    $c->enTurno();
    $buscar()->assertOk()->assertJsonPath('data', []);
    $this->postJson('/v1/conjunto/porteria/visitantes', ['registration_id' => $id, 'kind' => 'visitante'])->assertNotFound();

    Carbon::setTestNow(now()->addDay());
    $otro = Conjunto::armar();
    $otro->enTurno();
    $buscar()->assertOk()->assertJsonPath('data', []);
    $this->postJson('/v1/conjunto/porteria/visitantes', ['registration_id' => $id, 'kind' => 'visitante'])->assertNotFound();
    Sanctum::actingAs($c->celador);
    $buscar()->assertOk()->assertJsonCount(1, 'data');
});

it('sin autorización de datos no se guarda; repetir la cédula corrige y el cupo se respeta', function () {
    $c = Conjunto::armar();
    $i = invitarVisita($c->vecino('3', '301'));
    $cuantos = fn () => DB::table('complex_visit_registrations')->where('invitation_id', $i['id'])->count();

    registrarVisita($i['codigo'], ['consentimiento' => false])->assertUnprocessable()->assertJsonValidationErrors('consentimiento');
    registrarVisita($i['codigo'], ['placa' => ''])->assertUnprocessable()->assertJsonValidationErrors('placa');
    registrarVisita($i['codigo'], ['empresa' => 'bot'])->assertCreated();
    expect($cuantos())->toBe(0);

    registrarVisita($i['codigo'])->assertCreated();
    registrarVisita($i['codigo'], ['documento' => '1045678', 'nombre' => 'Marta Ruiz Díaz', 'vehiculo' => null])->assertCreated();
    expect($cuantos())->toBe(1);
    $r = DB::table('complex_visit_registrations')->where('invitation_id', $i['id'])->first();
    expect($r->name)->toBe('Marta Ruiz Díaz')->and($r->plate)->toBeNull();

    DB::table('complex_visit_registrations')->insert(array_map(fn ($n) => [
        'invitation_id' => $i['id'], 'name' => 'P', 'document' => "9000{$n}", 'phone' => '3000000000',
        'policy_version' => 'x', 'accepted_at' => now(),
    ], range(1, 29)));
    registrarVisita($i['codigo'], ['documento' => '777777'])->assertStatus(410)->assertJsonPath('reason', 'lleno');
});

it('la administración filtra por torre, apartamento, fecha y estado; las cifras cuadran y el celador no entra', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $luis = $c->vecino('5', '502');
    $una = invitarVisita($ana, titulo: 'Reunión');
    registrarVisita($una['codigo'])->assertCreated();
    registrarVisita($una['codigo'], ['documento' => '222222', 'nombre' => 'Pedro Gil', 'vehiculo' => null])->assertCreated();
    invitarVisita($luis, '2027-01-05');
    invitarVisita(Conjunto::armar()->vecino('3', '301'));

    Sanctum::actingAs($c->dueno);
    $ver = fn (string $q) => $this->getJson('/v1/conjunto/invitaciones?'.$q)->assertOk();
    $ver('')->assertJsonPath('cifras', ['invitaciones' => 2, 'registradas' => 2, 'entraron' => 0, 'apartamentos' => 2])
        ->assertJsonPath('torres', ['3', '5']);
    foreach (['torre=3' => 1, 'torre=T5&apartamento=502' => 1, 'torre=3&apartamento=502' => 0, 'hasta=2026-12-31' => 1,
        'fecha=creada&desde=2026-12-28&hasta=2026-12-28' => 2, 'estado=anulada' => 0, 'estado=vigente' => 2,
        'busca=pedro' => 1, 'busca=1.045.678' => 1, 'busca=%25' => 0] as $q => $n) {
        $r = $ver($q);
        expect([count($r->json('data')), $r->json('cifras.invitaciones'), $r->json('meta.total')])->toBe([$n, $n, $n], $q);
    }
    $ver('torre=3')->assertJsonPath('data.0.resident', $ana->name)->assertJsonPath('data.0.registered', 2)
        ->assertJsonPath('data.0.title', 'Reunión');
    $this->getJson("/v1/conjunto/invitaciones/{$una['id']}")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.document', '1045678');
    $this->get('/v1/conjunto/invitaciones/excel?torre=3')->assertOk();
    $this->getJson('/v1/conjunto/me')->assertJsonPath('permissions.visitas.view', true);

    Sanctum::actingAs(Conjunto::armar()->dueno);
    $this->getJson("/v1/conjunto/invitaciones/{$una['id']}")->assertNotFound();
    Sanctum::actingAs($c->celador);
    foreach (['', '/excel', '/'.$una['id']] as $ruta) {
        $this->getJson('/v1/conjunto/invitaciones'.$ruta)->assertForbidden();
    }
});

it('a los 30 días se olvida a quien no llegó; quien entró, al año; las cantidades quedan', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $i = invitarVisita($ana);
    registrarVisita($i['codigo'])->assertCreated();
    registrarVisita($i['codigo'], ['documento' => '222222', 'nombre' => 'Pedro Gil'])->assertCreated();
    $c->enTurno();
    $id = $this->postJson('/v1/conjunto/porteria/invitados', ['document' => '1045678'])->json('data.0.registration_id');
    $this->postJson('/v1/conjunto/porteria/visitantes', ['registration_id' => $id, 'kind' => 'visitante'])->assertCreated();
    $nombres = fn () => DB::table('complex_visit_registrations')->where('invitation_id', $i['id'])->orderBy('id')->pluck('name')->all();

    Carbon::setTestNow('2027-01-27 12:00');
    $this->artisan('visitantes:anonimizar')->assertSuccessful();
    expect($nombres())->toBe(['Marta Ruiz', 'Pedro Gil']);
    Carbon::setTestNow('2027-01-28 12:00');
    $this->artisan('visitantes:anonimizar')->assertSuccessful();
    expect($nombres())->toBe(['Marta Ruiz', null]);
    Carbon::setTestNow('2027-12-30 12:00');
    $this->artisan('visitantes:anonimizar')->assertSuccessful();
    expect($nombres())->toBe([null, null]);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/invitaciones')->assertJsonPath('data.0.registered', 2)->assertJsonPath('data.0.entered', 1);
});

it('al darse de baja, los enlaces que ya compartió dejan de servir', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $i = invitarVisita($ana);
    app(BajaDeLaCuenta::class)->anonimizar($ana);
    registrarVisita($i['codigo'])->assertStatus(410);
});
