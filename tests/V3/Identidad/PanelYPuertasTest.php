<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('el admin gestor modifica usuarios y el de consulta solo los mira', function () {
    $gestor = Personas::con(4);
    $consulta = Personas::con(4, ['nivel' => Area::NIVEL_CONSULTA]);
    $otro = Personas::con(1);

    expect($gestor->access_level)->toBe('gestor')->and($consulta->access_level)->toBe('consulta');

    Sanctum::actingAs($consulta);
    $this->getJson('/v1/admin/me/permissions')->assertOk()->assertJsonPath('access_level', 'consulta');
    $this->getJson('/v1/admin/users?rol=1&page=1&search=PERSONA PRUEBA')->assertOk()
        ->assertJsonPath('meta.total', fn ($n) => $n >= 1)
        ->assertJsonPath('summary.compradores', fn ($n) => $n >= 1);
    $this->putJson("/v1/admin/users/{$otro->getKey()}", ['name' => 'Cambio'])
        ->assertForbidden()->assertJsonFragment(['message' => 'Tu acceso es de solo consulta. Para modificar esta sección '
            .'pídele a Tecnología que te cambie el nivel a gestor.']);

    Sanctum::actingAs($gestor);
    $this->putJson("/v1/admin/users/{$otro->getKey()}", ['name' => 'Cambio'])
        ->assertOk()->assertJsonPath('name', 'Cambio')->assertJsonPath('rol', 1)->assertJsonPath('state', 1);
});

it('cambiar el rol desde el panel mueve las filas V3 y cierra las sesiones', function () {
    $admin = Personas::con(4);
    $persona = Personas::con(1);
    $persona->createToken('auth_token');

    Sanctum::actingAs($admin);
    $this->putJson("/v1/admin/users/{$persona->getKey()}", ['rol' => 3, 'document' => '1090'])
        ->assertOk()->assertJsonPath('rol', 3);

    $fresco = User::find($persona->getKey());
    expect($fresco->rolesV3())->toBe(['platform:courier'])
        ->and($fresco->domiciliary->document)->toBe('1090')
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $persona->getKey())->count())->toBe(0);

    $area = Area::where('code', 'calidad')->value('id');
    $this->putJson("/v1/admin/users/{$persona->getKey()}", ['rol' => 4, 'area_id' => $area, 'access_level' => 'consulta'])
        ->assertOk()->assertJsonPath('rol', 4);

    $fresco = User::find($persona->getKey());
    expect($fresco->rolesV3())->toBe(['platform:admin_consulta'])->and($fresco->area_id)->toBe($area);

    $this->putJson("/v1/admin/users/{$persona->getKey()}", ['rol' => 6])->assertUnprocessable();
    $this->putJson("/v1/admin/users/{$admin->getKey()}", ['rol' => 1])->assertUnprocessable();
});

it('el panel crea una cuenta con su rol, y asignar área cambia gestor por consulta', function () {
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);

    $id = $this->postJson('/v1/admin/users', [
        'name' => 'Inversora Prueba', 'email' => 'inversora-v3@vecipaya.test', 'password' => 'secreta123', 'rol' => 7,
    ])->assertCreated()->json('user_id');

    expect(User::find($id)->rol)->toBe(7);

    $equipo = Personas::con(4);
    $this->putJson("/v1/admin/areas-members/{$equipo->getKey()}", ['access_level' => 'consulta'])->assertOk();
    expect(User::find($equipo->getKey())->access_level)->toBe('consulta');

    $this->getJson('/v1/admin/areas-members')->assertOk()
        ->assertJsonFragment(['user_id' => $equipo->getKey(), 'access_level' => 'consulta']);
});

it('cada puerta deja pasar a su rol y a nadie más', function (string $puerta, int $rol, array $otros) {
    Route::middleware(['api', 'auth:sanctum', 'cuenta.habilitada', $puerta])
        ->get('/v1/prueba-de-puerta', fn () => ['ok' => true]);

    Sanctum::actingAs(Personas::con($rol));
    $this->getJson('/v1/prueba-de-puerta')->assertOk();

    foreach ($otros as $otro) {
        Sanctum::actingAs(Personas::con($otro));
        $this->getJson('/v1/prueba-de-puerta')->assertForbidden();
    }
})->with([
    'admin' => ['admin', 4, [1, 7]],
    'inversionista' => ['inversionista', 7, [1, 4]],
    'conjunto (celador)' => ['conjunto', 6, [1, 4]],
    'conjunto (dueño)' => ['conjunto:dueno', 5, [6]],
    'módulo de usuarios' => ['modulo:usuarios,gestionar', 4, []],
]);

it('la puerta del negocio rechaza a quien no tiene el rol 2', function () {
    Route::middleware(['api', 'auth:sanctum', 'negocio'])->get('/v1/prueba-de-negocio', fn () => ['ok' => true]);

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/prueba-de-negocio')->assertForbidden()
        ->assertJsonPath('message', 'Esta sección es para quien administra un negocio.');
});

it('un área que no ve el módulo deja al admin fuera', function () {
    Route::middleware(['api', 'auth:sanctum', 'admin', 'modulo:usuarios'])->get('/v1/prueba-de-modulo', fn () => ['ok' => true]);

    Sanctum::actingAs(Personas::con(4, ['area' => 'sst']));
    $this->getJson('/v1/prueba-de-modulo')->assertForbidden();
});

it('la app entra con su rol de runtime y no puede escribir el catálogo de roles', function () {
    expect(DB::selectOne('select current_user as u')->u)->toBe(config('database.connections.pgsql_v3.username'));

    // Dentro de una transacción anidada: el error deshace solo su punto de guardado.
    expect(fn () => DB::transaction(fn () => DB::table('roles')->insert(['scope' => 'platform', 'name' => 'intruso'])))
        ->toThrow(QueryException::class, 'permission denied');
    expect(fn () => DB::transaction(fn () => DB::table('roles')->where('name', 'buyer')->update(['name' => 'x'])))
        ->toThrow(QueryException::class, 'permission denied');

    expect(DB::table('roles')->where('name', 'buyer')->exists())->toBeTrue();
});
