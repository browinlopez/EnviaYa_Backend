<?php

// El rol abre la puerta pero el acceso vive en otras filas: cambiarlo a medias dejaba llaves.

use App\Models\Conjunto\ComplexStaff;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

function comoDelPanelDeUsuarios(): User
{
    $u = Personas::con(4);
    Sanctum::actingAs($u);

    return $u;
}

function unConjuntoCualquiera(string $nombre = 'Los Almendros'): int
{
    return (int) DB::table('residential_complexes')->insertGetId([
        'name' => $nombre, 'address' => 'Carrera 51B #87-50',
    ]);
}

function unTenderoConTienda(): User
{
    return Tiendas::conDueno(['name' => 'Tienda La Esquina'])[0];
}

test('subir a alguien a rol de conjunto sin decir cual exige el conjunto', function () {
    comoDelPanelDeUsuarios();
    $persona = Personas::con(1);

    $this->putJson("/v1/admin/users/{$persona->user_id}", ['rol' => ComplexStaff::ROL_DUENO])
        ->assertStatus(422);

    // Ni el rol a medias ni una ficha suelta.
    expect((int) User::find($persona->user_id)->rol)->toBe(1);
    expect(ComplexStaff::where('user_id', $persona->user_id)->count())->toBe(0);
});

test('con el conjunto puesto, el cambio crea la ficha que lo hace servir', function () {
    comoDelPanelDeUsuarios();
    $conjunto = unConjuntoCualquiera();
    $persona = Personas::con(1);

    $this->putJson("/v1/admin/users/{$persona->user_id}", [
        'rol' => ComplexStaff::ROL_DUENO,
        'complex_id' => $conjunto,
    ])->assertOk();

    $ficha = ComplexStaff::where('user_id', $persona->user_id)->first();

    expect($ficha)->not->toBeNull();
    expect((int) $ficha->complex_id)->toBe($conjunto);
    expect($ficha->role)->toBe(ComplexStaff::DUENO);
    expect($ficha->state)->toBeTrue();
});

test('y entonces la cuenta entra de verdad al panel de aliados', function () {
    comoDelPanelDeUsuarios();
    $conjunto = unConjuntoCualquiera();
    $persona = Personas::con(1);

    $this->putJson("/v1/admin/users/{$persona->user_id}", [
        'rol' => ComplexStaff::ROL_DUENO,
        'complex_id' => $conjunto,
    ])->assertOk();

    // Lo que fallaba no era el 422: era que la cuenta quedaba muda.
    Sanctum::actingAs(User::find($persona->user_id));
    $this->getJson('/v1/conjunto/residentes')->assertOk();
});

test('un comprador nuevo por cambio de rol recibe su ficha de comprador', function () {
    comoDelPanelDeUsuarios();
    $persona = Personas::con(3);
    expect(DB::table('buyers')->where('user_id', $persona->user_id)->exists())->toBeFalse();

    $this->putJson("/v1/admin/users/{$persona->user_id}", ['rol' => 1])->assertOk();

    // Sin fila de comprador la app falla al cargar su perfil.
    expect(DB::table('buyers')->where('user_id', $persona->user_id)->exists())->toBeTrue();
});

test('subir a alguien a personal interno exige un area', function () {
    comoDelPanelDeUsuarios();
    $persona = Personas::con(1);

    // Un rol 4 sin área es una cuenta que el propio login rechaza.
    $this->putJson("/v1/admin/users/{$persona->user_id}", ['rol' => 4])
        ->assertStatus(422);

    expect((int) User::find($persona->user_id)->rol)->toBe(1);
});

test('crear un rol 4 desde el panel tambien exige el area', function () {
    comoDelPanelDeUsuarios();

    $this->postJson('/v1/admin/users', [
        'name' => 'Sin Area', 'email' => 'sin.area@ejemplo.test',
        'password' => 'Local2026*', 'rol' => 4,
    ])->assertStatus(422);
});

test('a un tendero con tienda no se le cambia el rol de paso', function () {
    comoDelPanelDeUsuarios();
    $tendero = unTenderoConTienda();

    $r = $this->putJson("/v1/admin/users/{$tendero->user_id}", ['rol' => 1])
        ->assertStatus(422);

    // El mensaje dice dónde se resuelve: sin eso el rechazo es un muro.
    expect($r->json('message'))->toContain('Propietarios');
    expect((int) User::find($tendero->user_id)->rol)->toBe(2);
});

test('al administrador de un conjunto tampoco, para no dejarlo sin cabeza', function () {
    comoDelPanelDeUsuarios();
    $dueno = Conjunto::personal(ComplexStaff::ROL_DUENO, unConjuntoCualquiera('Villa Carolina'));

    $r = $this->putJson("/v1/admin/users/{$dueno->user_id}", ['rol' => 1])
        ->assertStatus(422);

    expect($r->json('message'))->toContain('Villa Carolina');
});

test('a un celador si, y su ficha se DESACTIVA en vez de borrarse', function () {
    comoDelPanelDeUsuarios();
    $celador = Conjunto::personal(ComplexStaff::ROL_CELADOR, unConjuntoCualquiera());

    $this->putJson("/v1/admin/users/{$celador->user_id}", ['rol' => 1])->assertOk();

    // Tiene entradas de portería a su nombre: borrar la ficha dejaría constancias sin autor.
    $ficha = ComplexStaff::where('user_id', $celador->user_id)->first();
    expect($ficha)->not->toBeNull();
    expect($ficha->state)->toBeFalse();

    Sanctum::actingAs(User::find($celador->user_id));
    $this->getJson('/v1/conjunto/resumen')->assertForbidden();
});

test('una ficha de conjunto que se quedo atras NO vale como llave', function () {
    // El estado que el panel ya no crea, pero puede llegar por una carga de datos o un arreglo a mano.
    $persona = Personas::con(1);
    ComplexStaff::create([
        'user_id' => $persona->user_id, 'complex_id' => unConjuntoCualquiera(),
        'role' => ComplexStaff::DUENO, 'state' => true,
    ]);

    Sanctum::actingAs($persona);

    $this->getJson('/v1/conjunto/residentes')->assertForbidden();
    $this->getJson('/v1/conjunto/resumen')->assertForbidden();
});

test('una cadena de propiedad que se quedo atras tampoco', function () {
    $tendero = unTenderoConTienda();

    Sanctum::actingAs($tendero);
    $this->getJson('/v1/negocio/me')->assertOk();

    // Sin membresía activa no hay rol 2, aunque `business_owners` siga intacta (ADR-002).
    DB::table('business_memberships')->where('user_id', $tendero->user_id)->update(['is_active' => false]);
    expect(DB::table('business_owners as o')->join('owners as w', 'w.id', '=', 'o.owner_id')
        ->where('w.user_id', $tendero->user_id)->exists())->toBeTrue();

    Sanctum::actingAs(User::find($tendero->user_id));
    $this->getJson('/v1/negocio/me')->assertForbidden();
});

// Sin `Sanctum::actingAs`: fijaría al admin y el token de la víctima nunca se comprobaría.
function tokenDelPanel(): string
{
    return Personas::con(4)->createToken('panel')->plainTextToken;
}

test('desactivar una cuenta le cierra las sesiones que ya tenia', function () {
    $delPanel = tokenDelPanel();

    $persona = Personas::con(1);
    $suyo = $persona->createToken('app')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$suyo}")
        ->getJson('/v1/profile')->assertOk();

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', "Bearer {$delPanel}")
        ->putJson("/v1/admin/users/{$persona->user_id}", ['state' => 0])
        ->assertOk();

    // Sin `forgetGuards()` el guardia contestaría con el usuario de la petición anterior.
    $this->app['auth']->forgetGuards();

    // Apagar la cuenta bloqueaba el login, no la sesión ya abierta.
    $this->withHeader('Authorization', "Bearer {$suyo}")
        ->getJson('/v1/profile')->assertUnauthorized();
});

test('cambiar de rol tambien: el token se emitio para otra puerta', function () {
    $delPanel = tokenDelPanel();
    $conjunto = unConjuntoCualquiera();

    $persona = Personas::con(1);
    $suyo = $persona->createToken('app')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$delPanel}")
        ->putJson("/v1/admin/users/{$persona->user_id}", [
            'rol' => ComplexStaff::ROL_CELADOR, 'complex_id' => $conjunto,
        ])->assertOk();

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', "Bearer {$suyo}")
        ->getJson('/v1/profile')->assertUnauthorized();
});

test('editar el telefono de un dueno no le pide el conjunto otra vez', function () {
    comoDelPanelDeUsuarios();
    $dueno = Conjunto::personal(ComplexStaff::ROL_DUENO, unConjuntoCualquiera());

    // El panel manda el rol siempre: corregir un teléfono no puede pedir el conjunto.
    $this->putJson("/v1/admin/users/{$dueno->user_id}", [
        'rol' => ComplexStaff::ROL_DUENO, 'phone' => '3001234567',
    ])->assertOk();

    expect(User::find($dueno->user_id)->phone)->toBe('3001234567');
    expect(ComplexStaff::where('user_id', $dueno->user_id)->where('is_active', true)->count())->toBe(1);
});

test('el area no se toca desde esta pantalla si el rol no cambia', function () {
    comoDelPanelDeUsuarios();
    $otro = Personas::con(4, ['area' => 'marketing']);

    // Control → Áreas tiene salvaguardas que esta pantalla no; aquí sería una puerta sin ellas.
    $this->putJson("/v1/admin/users/{$otro->user_id}", ['area_id' => null, 'rol' => 4])
        ->assertOk();

    expect(User::find($otro->user_id)->area_id)->not->toBeNull();
});
