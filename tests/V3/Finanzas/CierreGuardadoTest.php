<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El martes 5 de enero: la tienda abre de 7:00 a 21:00 y vende $7.000 en efectivo por mostrador.
/** @return array{0: User, 1: Business} */
function diaConHorario(string $hora = '18:00:00', ?array $franja = ['07:00', '21:00']): array
{
    Carbon::setTestNow(Carbon::parse('2027-01-05 12:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    if ($franja !== null) {
        test()->putJson('/v1/negocio/horario', ['semana' => [2 => [['abre' => $franja[0], 'cierra' => $franja[1]]]]])->assertOk();
    }
    $arroz = Surtido::oferta($negocio, 3500, 10);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    Carbon::setTestNow(Carbon::parse("2027-01-05 {$hora}", 'America/Bogota'));

    return [$dueno, $negocio];
}

function cerrarElDia(array $datos = []): TestResponse
{
    return test()->postJson('/v1/negocio/cierre-del-dia/cerrar', $datos, ['Idempotency-Key' => (string) Str::uuid()]);
}

function administradorDelCierre(User $dueno, int $negocio): User
{
    Sanctum::actingAs($dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Ana Cajera', 'email' => 'ana-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$negocio],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);

    return User::findOrFail($id);
}

it('antes de terminar el horario no deja cerrar y dice desde qué hora', function () {
    diaConHorario('18:00:00');

    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()
        ->assertJsonPath('puede_cerrar.habilitado', false)
        ->assertJsonPath('puede_cerrar.motivo', 'Se habilita a las 9:01 p. m., cuando termina tu horario.');
    cerrarElDia(['contado' => 7000])->assertStatus(422)->assertJsonPath('code', 'aun_abierta');
    expect(DB::table('cash_day_closings')->count())->toBe(0)->and(DB::table('cash_day_counts')->count())->toBe(0);
});

it('a las 9:01 cierra: guarda el conteo, quién cerró y la foto del día', function () {
    [$dueno] = diaConHorario('21:01:00');

    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->assertJsonPath('puede_cerrar.habilitado', true)
        ->assertJsonPath('cierre', null);
    cerrarElDia(['contado' => 6500, 'nota' => 'Di mal un vuelto'])->assertCreated()
        ->assertJsonPath('estado', 'falto')->assertJsonPath('diferencia', -500)
        ->assertJsonPath('quien', $dueno->name)->assertJsonPath('veces', 1);

    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk();
    expect($c->json('cierre.contado'))->toBe(6500)->and($c->json('cuadre.contado'))->toBe(6500);
    $foto = json_decode((string) DB::table('cash_day_closings')->value('snapshot'), true);
    expect((float) $foto['caja']['debes_tener'])->toBe(7000.0)->and($foto)->not->toHaveKey('cierre');
});

it('sin conteo nuevo usa el último que se hizo hoy; sin ninguno pide contar', function () {
    diaConHorario('21:30:00');
    cerrarElDia()->assertStatus(422)->assertJsonValidationErrors('contado');

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    cerrarElDia()->assertCreated()->assertJsonPath('estado', 'cuadro')->assertJsonPath('contado', 7000);
});

it('sin horario se puede cerrar y avisa que lo ponga', function () {
    diaConHorario('10:00:00', null);
    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->assertJsonPath('puede_cerrar.habilitado', true)
        ->assertJsonPath('puede_cerrar.motivo', 'Pon tu horario para que el cierre se habilite al terminar.');
    cerrarElDia(['contado' => 7000])->assertCreated();
});

it('si el horario llega a medianoche, se habilita media hora antes', function () {
    diaConHorario('23:20:00', ['18:00', '02:00']);
    cerrarElDia(['contado' => 7000])->assertStatus(422)->assertJsonPath('code', 'aun_abierta');

    Carbon::setTestNow(Carbon::parse('2027-01-05 23:31:00', 'America/Bogota'));
    cerrarElDia(['contado' => 7000])->assertCreated();
});

it('se puede volver a cerrar: vale el último y el dueño ve los dos', function () {
    diaConHorario('21:05:00');
    $primero = cerrarElDia(['contado' => 7200, 'nota' => 'Sobra, reviso'])->assertCreated()->json('id');
    cerrarElDia(['contado' => 7000])->assertCreated()->assertJsonPath('veces', 2);

    $this->getJson('/v1/negocio/cierres?desde=2027-01-04&hasta=2027-01-05')->assertOk()
        ->assertJsonPath('data.0.fecha', '2027-01-05')->assertJsonPath('data.0.estado', 'cuadro')
        ->assertJsonPath('data.0.veces', 2)->assertJsonPath('data.1.estado', 'sin_cerrar');
    $this->getJson("/v1/negocio/cierres/{$primero}")->assertOk()
        ->assertJsonPath('data.cierre.estado', 'sobro')->assertJsonCount(2, 'data.cierres_del_dia');
});

it('la foto no se mueve si después cambia el día, y el detalle dice qué cambió', function () {
    [, $negocio] = diaConHorario('21:05:00');
    $id = cerrarElDia(['contado' => 7000])->assertCreated()->json('id');

    $arroz = Surtido::oferta($negocio, 1000, 10);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $d = $this->getJson("/v1/negocio/cierres/{$id}")->assertOk();
    expect((float) $d->json('data.foto.caja.debes_tener'))->toBe(7000.0)
        ->and(collect($d->json('data.cambios'))->pluck('campo')->all())->toContain('caja.debes_tener', 'mostrador.total');
});

it('el administrador cierra a su nombre, pero el historial es del dueño', function () {
    [$dueno, $negocio] = diaConHorario('21:05:00');
    $admin = administradorDelCierre($dueno, (int) $negocio->id);

    Sanctum::actingAs($admin);
    $id = cerrarElDia(['contado' => 7000])->assertCreated()->assertJsonPath('quien', 'Ana Cajera')->json('id');
    $this->getJson('/v1/negocio/cierres')->assertForbidden();
    $this->getJson("/v1/negocio/cierres/{$id}")->assertForbidden();

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/cierres')->assertOk()->assertJsonPath('data.0.quien', 'Ana Cajera');
});

it('el panel ve los cierres de la tienda y descarga el Excel y el PDF', function () {
    [, $negocio] = diaConHorario('21:05:00');
    $id = cerrarElDia(['contado' => 6000, 'nota' => 'Faltan mil'])->assertCreated()->json('id');

    $this->get('/v1/negocio/cierres/excel?desde=2027-01-01&hasta=2027-01-05')->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $this->get("/v1/negocio/cierres/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierres?desde=2027-01-05&hasta=2027-01-05")->assertOk()
        ->assertJsonPath('data.0.estado', 'falto')->assertJsonPath('data.0.nota', 'Faltan mil');
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierres/{$id}")->assertOk()
        ->assertJsonPath('data.cierre.diferencia', -1000);
    $this->get("/v1/admin/tiendas/{$negocio->id}/cierres/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get("/v1/admin/tiendas/{$negocio->id}/cierres/excel")->assertOk();
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierres/999999")->assertNotFound();
});
