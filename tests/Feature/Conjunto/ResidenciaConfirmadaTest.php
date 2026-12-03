<?php

use App\Jobs\EnviarAvisoPush;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Rol;
use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

// Decir «vivo en el 502» ya no basta para abrirle la puerta a nadie: lo confirma el administrador.
function vecinoQueGuarda(int $complexId, string $torre = '3', string $apto = '502'): User
{
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);
    $u = User::factory()->create(['rol' => 1, 'name' => 'Ana Ruiz']);
    $buyerId = DB::table('buyer')->insertGetId(
        ['user_id' => $u->user_id, 'qualification' => 0, 'state' => 1, 'belongs_to_complex' => 1],
        'buyer_id',
    );
    DB::table('buyer_complex')->insert(['buyer_id' => $buyerId, 'complex_id' => $complexId]);

    Sanctum::actingAs($u);
    test()->postJson('/v1/users/addresses/add', [
        'user_id' => $u->user_id, 'address' => 'Calle 84', 'complex_id' => $complexId,
        'tower' => $torre, 'apartment' => $apto,
    ])->assertCreated();

    return $u;
}

function administradorDe(int $complexId): User
{
    $u = User::factory()->create(['rol' => ComplexStaff::ROL_DUENO]);
    ComplexStaff::create(['user_id' => $u->user_id, 'complex_id' => $complexId, 'role' => ComplexStaff::DUENO, 'state' => true]);

    return $u;
}

function direccionDe(User $u): UserAddress
{
    return UserAddress::where('user_id', $u->user_id)->firstOrFail();
}

beforeEach(fn () => Queue::fake());

test('la dirección nueva en un conjunto queda por confirmar y no recibe visitas', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);

    expect(direccionDe($vecina)->residency_state)->toBe('pendiente');

    Sanctum::actingAs($c['user']);
    $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertStatus(422)->assertJsonPath('reason', 'sin_residentes');

    Sanctum::actingAs($vecina);
    $this->getJson('/v1/porteria/visitas')->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('residencia', 'pendiente');
    $this->postJson('/v1/users/addresses', ['user_id' => $vecina->user_id])
        ->assertOk()->assertJsonPath('0.residency_state', 'pendiente');
});

test('la dirección sin conjunto no tiene residencia', function () {
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);
    $u = User::factory()->create(['rol' => 1]);
    $a = UserAddress::create(['user_id' => $u->user_id, 'address' => 'Calle 1', 'state' => true]);

    expect($a->residency_state)->toBeNull();
});

test('el administrador ve quién espera, lo confirma y al vecino le llega el aviso', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    $admin = administradorDe($c['complexId']);
    $id = direccionDe($vecina)->address_id;

    Sanctum::actingAs($admin);
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.address_id', $id)
        ->assertJsonPath('data.0.name', 'Ana Ruiz')
        ->assertJsonPath('data.0.tower', '3');

    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk()
        ->assertJsonPath('residency_state', 'confirmada');

    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertJsonPath('total', 0);
    expect(direccionDe($vecina)->residency_reviewed_by)->toBe($admin->user_id);

    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => (int) $job->userId === (int) $vecina->user_id
            && $job->datos['tipo'] === 'residencia_confirmada',
    );

    Sanctum::actingAs($c['user']);
    $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertCreated()->assertJsonPath('residents_notified', 1);

    Sanctum::actingAs($vecina);
    $this->getJson('/v1/porteria/visitas')->assertJsonCount(1, 'data')
        ->assertJsonPath('residencia', 'confirmada');
});

test('confirmar dos veces no vuelve a avisar', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    Sanctum::actingAs(administradorDe($c['complexId']));
    $id = direccionDe($vecina)->address_id;

    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk();
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk();

    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => $job->datos['tipo'] === 'residencia_confirmada',
    );
    expect(Queue::pushed(EnviarAvisoPush::class, fn ($job) => $job->datos['tipo'] === 'residencia_confirmada'))
        ->toHaveCount(1);
});

test('quitar a un residente confirmado le cierra las visitas', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    $admin = administradorDe($c['complexId']);
    $id = direccionDe($vecina)->address_id;

    Sanctum::actingAs($admin);
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertOk();

    Sanctum::actingAs($c['user']);
    $solicitud = $this->postJson('/v1/conjunto/porteria/autorizaciones', [
        'visitor_name' => 'Juan', 'tower' => '3', 'apartment' => '502',
    ])->assertCreated()->json('id');

    Sanctum::actingAs($admin);
    $this->postJson("/v1/conjunto/residentes/{$id}/rechazar")->assertOk()
        ->assertJsonPath('residency_state', 'rechazada');

    Sanctum::actingAs($vecina);
    $this->postJson("/v1/porteria/visitas/{$solicitud}/respuesta", ['decision' => 'si'])->assertNotFound();
    $this->getJson('/v1/porteria/visitas')->assertJsonPath('residencia', 'rechazada');

    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => (int) $job->userId === (int) $vecina->user_id
            && $job->datos['tipo'] === 'residencia_rechazada',
    );
});

test('volver a guardar el mismo apartamento ya confirmado no pide otra confirmación', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    Sanctum::actingAs(administradorDe($c['complexId']));
    $this->postJson('/v1/conjunto/residentes/'.direccionDe($vecina)->address_id.'/confirmar')->assertOk();

    $otra = UserAddress::create([
        'user_id' => $vecina->user_id, 'address' => 'Calle 84', 'complex_id' => $c['complexId'],
        'tower' => ' 3', 'apartment' => '502 ', 'state' => true,
    ]);
    $vecino = UserAddress::create([
        'user_id' => $vecina->user_id, 'address' => 'Calle 84', 'complex_id' => $c['complexId'],
        'tower' => '1', 'apartment' => '101', 'state' => true,
    ]);

    expect($otra->residency_state)->toBe('confirmada')
        ->and($vecino->residency_state)->toBe('pendiente');
});

test('el administrador de otro conjunto no confirma a nadie de este', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    $otro = conjuntoConPersonal(ComplexStaff::DUENO);
    $id = direccionDe($vecina)->address_id;

    Sanctum::actingAs($otro['user']);
    $this->postJson("/v1/conjunto/residentes/{$id}/confirmar")->assertNotFound();
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertJsonPath('total', 0);

    expect(direccionDe($vecina)->residency_state)->toBe('pendiente');
});

test('el celador no confirma residentes', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);

    Sanctum::actingAs($c['user']);
    $this->postJson('/v1/conjunto/residentes/'.direccionDe($vecina)->address_id.'/confirmar')->assertForbidden();
    $this->getJson('/v1/conjunto/residentes/por-confirmar')->assertForbidden();
});

test('el vecino no se confirma a sí mismo', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);

    $this->postJson('/v1/conjunto/residentes/'.direccionDe($vecina)->address_id.'/confirmar')->assertForbidden();
});

test('el detalle de residentes dice quién está confirmado', function () {
    $c = conjuntoConPersonal();
    $vecina = vecinoQueGuarda($c['complexId']);
    Sanctum::actingAs(administradorDe($c['complexId']));

    $this->getJson('/v1/conjunto/residentes/detalle?tower=3')->assertOk()
        ->assertJsonPath('data.0.residency_state', 'pendiente')
        ->assertJsonPath('data.0.address_id', direccionDe($vecina)->address_id);
});

// Cuántos avisos «un vecino espera» le llegaron a esta persona.
function avisosDeEspera(User $u): int
{
    return DB::table('notifications')->where('user_id', $u->user_id)->where('tipo', 'residente_por_confirmar')->count();
}

test('al administrador le avisan cuando un vecino espera, y tocarlo lleva a esa dirección', function () {
    $c = conjuntoConPersonal();
    $admin = administradorDe($c['complexId']);
    $otroConjunto = administradorDe(conjuntoConPersonal()['complexId']);
    $vecina = vecinoQueGuarda($c['complexId']);
    $id = direccionDe($vecina)->address_id;

    expect(avisosDeEspera($admin))->toBe(1)
        ->and(avisosDeEspera($otroConjunto))->toBe(0)
        ->and(avisosDeEspera($c['user']))->toBe(0);

    Queue::assertPushed(
        EnviarAvisoPush::class,
        fn ($job) => (int) $job->userId === (int) $admin->user_id
            && $job->datos['tipo'] === 'residente_por_confirmar'
            && (int) $job->datos['address_id'] === $id
            && str_contains($job->cuerpo, 'Ana Ruiz')
            && $job->titulo === 'Un vecino espera confirmación',
    );
});

test('volver a guardar el mismo apartamento que espera no le avisa otra vez', function () {
    $c = conjuntoConPersonal();
    $admin = administradorDe($c['complexId']);
    $vecina = vecinoQueGuarda($c['complexId']);

    UserAddress::create([
        'user_id' => $vecina->user_id, 'address' => 'Calle 84', 'complex_id' => $c['complexId'],
        'tower' => '3 ', 'apartment' => ' 502', 'state' => true,
    ]);

    expect(avisosDeEspera($admin))->toBe(1);
});

test('si el apartamento ya estaba confirmado no se avisa a nadie', function () {
    $c = conjuntoConPersonal();
    $admin = administradorDe($c['complexId']);
    $vecina = vecinoQueGuarda($c['complexId']);
    Sanctum::actingAs($admin);
    $this->postJson('/v1/conjunto/residentes/'.direccionDe($vecina)->address_id.'/confirmar')->assertOk();
    DB::table('notifications')->where('user_id', $admin->user_id)->delete();

    $otra = UserAddress::create([
        'user_id' => $vecina->user_id, 'address' => 'Calle 84', 'complex_id' => $c['complexId'],
        'tower' => '3', 'apartment' => '502', 'state' => true,
    ]);

    expect($otra->residency_state)->toBe('confirmada')
        ->and(avisosDeEspera($admin))->toBe(0);
});

test('el administrador deshabilitado no recibe el aviso', function () {
    $c = conjuntoConPersonal();
    $admin = administradorDe($c['complexId']);
    $admin->forceFill(['state' => 0])->save();

    vecinoQueGuarda($c['complexId']);

    expect(avisosDeEspera($admin))->toBe(0);
});
