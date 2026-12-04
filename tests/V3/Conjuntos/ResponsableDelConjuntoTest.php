<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Conjunto\ComplexStaff;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function delPanelQueNombra(string $nivel = Area::NIVEL_GESTOR): User
{
    $persona = Personas::con(4, ['nivel' => $nivel]);
    Sanctum::actingAs($persona);

    return $persona;
}

// Recién creado, sin nadie: así nace un conjunto en el panel.
function conjuntoSinResponsable(string $nombre = 'Los Almendros'): int
{
    return (int) DB::table('residential_complexes')->insertGetId([
        'name' => $nombre, 'address' => 'Carrera 51B #87-50', 'towers_count' => 4, 'apartments_per_tower' => 50,
    ]);
}

function nombrarResponsable(int $conjunto, string $email, array $extra = []): TestResponse
{
    return test()->postJson("/v1/admin/complexes/{$conjunto}/owner", $extra + ['name' => 'Administración', 'email' => $email]);
}

function fichaDelPersonal(string $email): ?ComplexStaff
{
    return ComplexStaff::where('user_id', User::where('email', $email)->value('id'))->first();
}

function filaDelConjuntoEnElPanel(int $conjunto): array
{
    return collect(test()->getJson('/v1/admin/complexes')->assertOk()->json())->firstWhere('complex_id', $conjunto);
}

it('un conjunto recién creado sale marcado como sin administrador', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();

    expect(filaDelConjuntoEnElPanel($conjunto))->toMatchArray([
        'admin_user_id' => null, 'admin_email' => null, 'guards_count' => 0,
    ]);
});

it('nombrarlo deja la cuenta verificada, la ficha activa y la clave generada se devuelve una vez', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();

    $r = nombrarResponsable($conjunto, 'v3-almendros@vecipaya.test', ['phone' => '3001234567'])->assertCreated();

    $cuenta = User::where('email', 'v3-almendros@vecipaya.test')->firstOrFail();
    $ficha = fichaDelPersonal('v3-almendros@vecipaya.test');
    expect($cuenta->rol)->toBe(ComplexStaff::ROL_DUENO)
        ->and($cuenta->email_verified_at)->not->toBeNull()
        ->and($ficha->complex_id)->toBe($conjunto)
        ->and($ficha->role)->toBe(ComplexStaff::DUENO)
        ->and($ficha->is_active)->toBeTrue()
        ->and($r->json('password'))->toBeString()->not->toBeEmpty()
        ->and(Hash::check($r->json('password'), $cuenta->password))->toBeTrue();
});

it('la clave escrita a mano no se devuelve en la respuesta', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();

    $r = nombrarResponsable($conjunto, 'v3-mano@vecipaya.test', ['password' => 'unaClaveLarga123'])->assertCreated();

    expect($r->json('password'))->toBeNull()
        ->and(Hash::check('unaClaveLarga123', User::where('email', 'v3-mano@vecipaya.test')->value('password')))->toBeTrue();
});

it('el administrador nombrado entra a su panel y ve SU conjunto, no el del vecino', function () {
    delPanelQueNombra();
    $suyo = conjuntoSinResponsable('Los Almendros');
    conjuntoSinResponsable('Villa Carolina');
    nombrarResponsable($suyo, 'v3-entra@vecipaya.test', ['password' => 'unaClaveLarga123'])->assertCreated();

    Sanctum::actingAs(User::where('email', 'v3-entra@vecipaya.test')->firstOrFail());
    $mio = $this->getJson('/v1/conjunto/me')->assertOk();

    expect($mio->json('complex.complex_id'))->toBe($suyo)
        ->and($mio->getContent())->not->toContain('Villa Carolina');
});

it('nombrar a otro administrador baja al anterior a celador, en la ficha y en el rol', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();
    nombrarResponsable($conjunto, 'v3-primera@vecipaya.test')->assertCreated();
    nombrarResponsable($conjunto, 'v3-segunda@vecipaya.test')->assertCreated();

    $anterior = User::where('email', 'v3-primera@vecipaya.test')->firstOrFail();
    expect(fichaDelPersonal('v3-primera@vecipaya.test')->role)->toBe(ComplexStaff::CELADOR)
        ->and(fichaDelPersonal('v3-segunda@vecipaya.test')->role)->toBe(ComplexStaff::DUENO)
        ->and($anterior->rol)->toBe(ComplexStaff::ROL_CELADOR)
        ->and(ComplexStaff::where('complex_id', $conjunto)->where('role', ComplexStaff::DUENO)->count())->toBe(1);
});

it('reponer el acceso del mismo administrador no lo duplica', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();

    nombrarResponsable($conjunto, 'v3-repone@vecipaya.test')->assertCreated();
    nombrarResponsable($conjunto, 'v3-repone@vecipaya.test')->assertOk()->assertJsonPath('message', 'Acceso repuesto.');

    expect(User::where('email', 'v3-repone@vecipaya.test')->count())->toBe(1)
        ->and(ComplexStaff::where('complex_id', $conjunto)->count())->toBe(1);
});

it('no convierte en administrador el correo de un comprador', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();
    $vecina = Personas::con(1);

    nombrarResponsable($conjunto, $vecina->email)->assertStatus(422);

    expect($vecina->fresh()->rol)->toBe(1)
        ->and(ComplexStaff::where('complex_id', $conjunto)->count())->toBe(0);
});

it('quien solo consulta ve el personal y no puede nombrar administrador', function () {
    delPanelQueNombra(Area::NIVEL_CONSULTA);
    $conjunto = conjuntoSinResponsable();

    $this->getJson("/v1/admin/complexes/{$conjunto}/staff")->assertOk();
    nombrarResponsable($conjunto, 'v3-nadie@vecipaya.test')->assertForbidden();

    expect(User::where('email', 'v3-nadie@vecipaya.test')->exists())->toBeFalse();
});

it('un conjunto que no existe responde 404 y no crea nada', function () {
    delPanelQueNombra();

    nombrarResponsable(999999999, 'v3-fantasma@vecipaya.test')->assertNotFound();

    expect(User::where('email', 'v3-fantasma@vecipaya.test')->exists())->toBeFalse();
});

it('crear desde usuarios una cuenta de conjunto sin decir cuál conjunto se rechaza', function () {
    delPanelQueNombra();

    $this->postJson('/v1/admin/users', [
        'name' => 'Administración', 'email' => 'v3-muda@vecipaya.test',
        'password' => 'unaClaveLarga123', 'rol' => ComplexStaff::ROL_DUENO,
    ])->assertStatus(422)->assertJsonValidationErrors('complex_id');

    expect(User::where('email', 'v3-muda@vecipaya.test')->exists())->toBeFalse();
});

it('los roles de siempre no piden conjunto y el comprador nace con su ficha', function () {
    delPanelQueNombra();

    $this->postJson('/v1/admin/users', [
        'name' => 'Vecina', 'email' => 'v3-vecina-panel@vecipaya.test', 'password' => 'unaClaveLarga123', 'rol' => 1,
    ])->assertCreated();

    $id = User::where('email', 'v3-vecina-panel@vecipaya.test')->value('id');
    expect(DB::table('buyers')->where('user_id', $id)->exists())->toBeTrue();
});

it('el personal separa al administrador de los celadores, y la lista de conjuntos dice lo mismo', function () {
    delPanelQueNombra();
    $conjunto = conjuntoSinResponsable();
    nombrarResponsable($conjunto, 'v3-admin-conj@vecipaya.test')->assertCreated();
    $this->postJson('/v1/admin/users', [
        'name' => 'Celador', 'email' => 'v3-cel@vecipaya.test', 'password' => 'unaClaveLarga123',
        'rol' => ComplexStaff::ROL_CELADOR, 'complex_id' => $conjunto,
    ])->assertCreated();

    $r = $this->getJson("/v1/admin/complexes/{$conjunto}/staff")->assertOk();

    expect($r->json('dueno.email'))->toBe('v3-admin-conj@vecipaya.test')
        ->and($r->json('celadores'))->toHaveCount(1)
        ->and($r->json('celadores.0.email'))->toBe('v3-cel@vecipaya.test')
        ->and(fichaDelPersonal('v3-cel@vecipaya.test')->complex_id)->toBe($conjunto)
        ->and(filaDelConjuntoEnElPanel($conjunto))->toMatchArray([
            'admin_email' => 'v3-admin-conj@vecipaya.test', 'guards_count' => 1,
        ]);
});

it('nombrar aquí a quien ya administra otro conjunto se rechaza y dice cuál', function () {
    delPanelQueNombra();
    $suyo = conjuntoSinResponsable('Villa Carolina');
    $otro = conjuntoSinResponsable('Los Mangos');
    nombrarResponsable($suyo, 'v3-admin-doble@vecipaya.test')->assertCreated();

    $r = nombrarResponsable($otro, 'v3-admin-doble@vecipaya.test')->assertStatus(422);

    expect($r->json('message'))->toContain('Villa Carolina')
        ->and(fichaDelPersonal('v3-admin-doble@vecipaya.test')->complex_id)->toBe($suyo);
});

it('a un celador de otro conjunto sí se le puede: el suyo no se queda sin cabeza', function () {
    delPanelQueNombra();
    $suyo = conjuntoSinResponsable('Villa Carolina');
    $otro = conjuntoSinResponsable('Los Mangos');
    $this->postJson('/v1/admin/users', [
        'name' => 'Celador', 'email' => 'v3-cel-asciende@vecipaya.test', 'password' => 'unaClaveLarga123',
        'rol' => ComplexStaff::ROL_CELADOR, 'complex_id' => $suyo,
    ])->assertCreated();

    // 200 y no 201: la cuenta ya existía, lo nuevo es su vínculo.
    nombrarResponsable($otro, 'v3-cel-asciende@vecipaya.test')->assertOk();

    $ficha = fichaDelPersonal('v3-cel-asciende@vecipaya.test');
    expect($ficha->complex_id)->toBe($otro)
        ->and($ficha->role)->toBe(ComplexStaff::DUENO);
});
