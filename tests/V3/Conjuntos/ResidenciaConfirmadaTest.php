<?php

declare(strict_types=1);

use App\Jobs\EnviarAvisoPush;
use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Decir «vivo en el 502» ya no basta para abrirle la puerta a nadie: lo confirma el administrador.
function direccionActiva(User $u): UserAddress
{
    return UserAddress::where('user_id', $u->getKey())->where('status', 1)->orderByDesc('id')->firstOrFail();
}

function estadoDeLaResidencia(User $u): ?string
{
    return DB::table('complex_unit_memberships')->where('user_id', $u->getKey())->whereNull('ended_at')
        ->value('confirmation_status');
}

beforeEach(fn () => Queue::fake());

it('la dirección nueva en un conjunto abre la residencia por confirmar y no recibe visitas', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);
    $c->enTurno();

    expect(estadoDeLaResidencia($vecina))->toBe('pending');

    $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertStatus(422)->assertJsonPath('reason', 'sin_residentes');

    Sanctum::actingAs($vecina);
    $this->getJson('/v1/porteria/visitas')->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('residencia', 'pendiente');
    $this->postJson('/v1/users/addresses', ['user_id' => $vecina->getKey()])
        ->assertOk()->assertJsonPath('0.residency_state', 'pendiente');
});

it('el administrador ve quién espera, lo confirma y al vecino le llega el aviso', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);
    $id = direccionActiva($vecina)->address_id;

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.address_id', $id)
        ->assertJsonPath('data.0.name', $vecina->name)
        ->assertJsonPath('data.0.tower', '3')
        ->assertJsonPath('data.0.residency_state', 'pendiente');

    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk()
        ->assertJsonPath('residency_state', 'confirmada');
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertJsonPath('total', 0);

    expect(estadoDeLaResidencia($vecina))->toBe('confirmed')
        ->and((int) DB::table('complex_unit_memberships')->where('user_id', $vecina->getKey())->value('reviewed_by'))
        ->toBe((int) $c->dueno->getKey());
    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => (int) $job->userId === (int) $vecina->getKey() && $job->datos['tipo'] === 'residencia_confirmada',
    );

    $c->enTurno();
    $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertCreated()->assertJsonPath('residents_notified', 1);

    Sanctum::actingAs($vecina);
    $this->getJson('/v1/porteria/visitas')->assertJsonCount(1, 'data')->assertJsonPath('residencia', 'confirmada');
});

it('confirmar dos veces no vuelve a avisar', function () {
    $c = Conjunto::armar();
    $id = direccionActiva($c->vecino('3', '502', confirmado: false))->address_id;

    Sanctum::actingAs($c->dueno);
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk();
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk();

    expect(Queue::pushed(EnviarAvisoPush::class, fn ($job) => $job->datos['tipo'] === 'residencia_confirmada'))
        ->toHaveCount(1);
});

it('quitar a un residente confirmado le cierra las visitas', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $c->enTurno();
    $solicitud = $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertCreated()->json('id');

    Sanctum::actingAs($c->dueno);
    $this->postJson('/v1/conjunto/residentes/'.direccionActiva($vecina)->address_id.'/rechazar')->assertOk()
        ->assertJsonPath('residency_state', 'rechazada');

    Sanctum::actingAs($vecina);
    $this->postJson("/v1/porteria/visitas/{$solicitud}/respuesta", ['decision' => 'si'])->assertNotFound();
    $this->getJson('/v1/porteria/visitas')->assertJsonPath('residencia', 'rechazada');
    Queue::assertPushed(EnviarAvisoPush::class, fn ($job) => $job->datos['tipo'] === 'residencia_rechazada');
});

it('volver al apartamento ya confirmado no pide otra confirmación; mudarse a otro sí', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $direccion = direccionActiva($vecina);

    $direccion->update(['state' => 0]);
    $c->direccion($vecina, 'Torre 3', 'Apto 502');
    expect(estadoDeLaResidencia($vecina))->toBe('confirmed');

    direccionActiva($vecina)->update(['tower' => '1', 'apartment' => '101']);
    expect(estadoDeLaResidencia($vecina))->toBe('pending');
});

it('el administrador de otro conjunto no confirma a nadie de este, y el celador tampoco', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);
    $id = direccionActiva($vecina)->address_id;

    Sanctum::actingAs(Conjunto::armar()->dueno);
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertNotFound();
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertJsonPath('total', 0);

    Sanctum::actingAs($c->celador);
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertForbidden();

    Sanctum::actingAs(Personas::con(1));
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertForbidden();

    expect(estadoDeLaResidencia($vecina))->toBe('pending');
});

it('la dirección sin conjunto no abre residencia', function () {
    $vecino = Personas::con(1);
    $d = UserAddress::create(['user_id' => $vecino->getKey(), 'address' => 'Calle 1', 'state' => 1]);

    expect($d->fresh()->residency_state)->toBeNull()
        ->and(DB::table('complex_unit_memberships')->where('user_id', $vecino->getKey())->count())->toBe(0);
});

it('el vecino no se confirma a sí mismo', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);

    Sanctum::actingAs($vecina);
    $this->postJson('/v1/conjunto/residentes/'.direccionActiva($vecina)->address_id.'/confirmar')->assertForbidden();
    expect(estadoDeLaResidencia($vecina))->toBe('pending');
});

it('el detalle de residentes dice quién está confirmado', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/residentes/detalle?tower=3')->assertOk()
        ->assertJsonPath('data.0.residency_state', 'pendiente')
        ->assertJsonPath('data.0.address_id', direccionActiva($vecina)->address_id);
});

// Cuántos avisos «un vecino espera» le llegaron a esta persona.
function avisosDeEspera(User $u): int
{
    return DB::table('notifications')->where('user_id', $u->getKey())->where('type', 'residente_por_confirmar')->count();
}

it('al administrador le avisan una vez cuando un vecino espera; al celador y a otro conjunto no', function () {
    $c = Conjunto::armar();
    $otro = Conjunto::armar();
    $vecina = $c->vecino('3', '502', confirmado: false);
    $id = direccionActiva($vecina)->address_id;

    expect(avisosDeEspera($c->dueno))->toBe(1)
        ->and(avisosDeEspera($c->celador))->toBe(0)
        ->and(avisosDeEspera($otro->dueno))->toBe(0);
    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => (int) $job->userId === (int) $c->dueno->getKey()
            && $job->datos['tipo'] === 'residente_por_confirmar'
            && (int) $job->datos['address_id'] === $id
            && $job->titulo === 'Un vecino espera confirmación'
            && str_contains($job->cuerpo, $vecina->name),
    );

    // Otra dirección al mismo apartamento no abre otra residencia ni vuelve a timbrar.
    $c->direccion($vecina, '3', '502');
    expect(avisosDeEspera($c->dueno))->toBe(1);
});

it('si vuelve al apartamento ya confirmado no se avisa; si se muda a otro, sí', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    DB::table('notifications')->where('user_id', $c->dueno->getKey())->delete();

    direccionActiva($vecina)->update(['state' => 0]);
    $c->direccion($vecina, '3', '502');
    expect(estadoDeLaResidencia($vecina))->toBe('confirmed')
        ->and(avisosDeEspera($c->dueno))->toBe(0);

    direccionActiva($vecina)->update(['tower' => '1', 'apartment' => '101']);
    expect(avisosDeEspera($c->dueno))->toBe(1);
});

it('el administrador deshabilitado no recibe el aviso', function () {
    $c = Conjunto::armar();
    $c->dueno->update(['state' => false]);

    $c->vecino('3', '502', confirmado: false);

    expect(avisosDeEspera($c->dueno))->toBe(0);
});
