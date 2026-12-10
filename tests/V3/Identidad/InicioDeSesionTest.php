<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\V3\Identidad\Personas;

// Las veinte claves que el login devolvía sobre MySQL (UsuarioResource::CAMPOS sin relaciones).
const CLAVES_DEL_USUARIO = [
    'user_id', 'name', 'email', 'email_verified_at', 'email_verified_by', 'email_verification_token',
    'email_verification_expires_at', 'two_factor_confirmed_at', 'phone', 'address', 'rol', 'area_id',
    'access_level', 'qualification', 'state', 'created_at', 'updated_at', 'policy_accepted_at',
    'policy_version', 'policy_ip',
];

const CLAVES_DE_LA_RELACION = [
    1 => ['buyer', ['buyer_id', 'user_id', 'qualification', 'belongs_to_complex', 'state']],
    2 => ['owner', ['owner_id', 'user_id', 'document_type_id', 'document_number', 'birthdate',
        'contact_secondary', 'notes', 'state', 'profile_photo', 'businesses']],
    3 => ['domiciliary', ['domiciliary_id', 'user_id', 'available', 'document', 'contract_media_id',
        'contract_signed_at', 'contract_city', 'qualification', 'state', 'registrado_por_negocio', 'businesses']],
];

function entrar(User $u): TestResponse
{
    return test()->postJson('/v1/login', ['email' => $u->email, 'password' => Personas::CLAVE]);
}

it('cada uno de los siete roles entra y la app recibe su rol y la forma de siempre', function (int $rol) {
    $r = entrar(Personas::con($rol))->assertOk()->assertJsonPath('user.rol', $rol);

    $usuario = $r->json('user');
    $esperadas = CLAVES_DEL_USUARIO;

    if (isset(CLAVES_DE_LA_RELACION[$rol])) {
        [$relacion, $claves] = CLAVES_DE_LA_RELACION[$rol];
        $esperadas[] = $relacion;
        expect(array_keys($usuario[$relacion]))->toEqualCanonicalizing($claves);
    }

    // Va para todos los roles, no sólo para el personal de un conjunto: también
    // se le pone clave provisional al dueño de un negocio dado de alta a mano.
    $esperadas[] = 'must_change_password';

    expect(array_keys($usuario))->toEqualCanonicalizing($esperadas)
        ->and($usuario['user_id'])->toBeInt()
        ->and($usuario['state'])->toBeTrue()
        ->and($usuario['email_verification_token'])->toBeNull()
        ->and($r->json('token'))->toBeString();
})->with([
    'comprador' => 1, 'negocio' => 2, 'domiciliario' => 3, 'admin' => 4,
    'dueño de conjunto' => 5, 'celador' => 6, 'inversionista' => 7,
]);

it('con varios roles gana el de más alcance: 4 > 7 > 5 > 6 > 2 > 3 > 1', function () {
    $u = Personas::con(1);
    $esperado = [1];

    foreach ([3, 2, 6, 5, 7, 4] as $rol) {
        Personas::darRol($u, $rol);
        $u->olvidarRoles();
        $esperado[] = $rol;

        $sql = DB::table('users as u')->where('u.id', $u->getKey())
            ->value(DB::raw(RolesDelUsuario::sqlDelRol('u.id')));

        expect($u->rol)->toBe($rol)->and((int) $sql)->toBe($rol);
    }

    expect(RolesDelUsuario::elegir(['platform:buyer', 'complex:guard', 'business:owner']))->toBe(6)
        ->and(RolesDelUsuario::elegir([]))->toBeNull();
});

it('una membresía inactiva no da el rol', function () {
    $u = Personas::con(1);
    Personas::darRol($u, 6);
    DB::table('complex_role_memberships')->where('user_id', $u->getKey())->update(['is_active' => false]);

    expect(User::find($u->getKey())->rol)->toBe(1);
});

it('la clave equivocada, la cuenta apagada y el correo sin verificar no entran', function () {
    $u = Personas::con(1);
    $this->postJson('/v1/login', ['email' => $u->email, 'password' => 'otra-clave'])->assertUnauthorized();

    $u->forceFill(['state' => false])->save();
    entrar($u)->assertForbidden()->assertJsonPath('reason', 'account_disabled');

    $u->forceFill(['state' => true, 'email_verified_at' => null])->save();
    entrar($u)->assertForbidden();
});

it('el token de Sanctum abre el perfil y la cuenta apagada pierde la sesión', function () {
    $u = Personas::con(3);
    $token = entrar($u)->json('token');

    $this->withToken($token)->getJson('/v1/profile')
        ->assertOk()
        ->assertJsonPath('user_id', $u->getKey())
        ->assertJsonPath('rol', 3)
        ->assertJsonPath('domiciliary.domiciliary_id', $u->domiciliary->domiciliary_id);

    DB::table('users')->where('id', $u->getKey())->update(['status' => 0]);
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/v1/profile')->assertForbidden()->assertJsonPath('reason', 'account_disabled');
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $u->getKey())->count())->toBe(0);
});

it('cerrar sesión borra solo el token de esta sesión', function () {
    $u = Personas::con(1);
    $token = entrar($u)->json('token');

    $this->withToken($token)->postJson('/v1/logout')->assertOk();

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $u->getKey())->count())->toBe(0);
});

it('el perfil nunca devuelve la huella del token de verificación (ADR-002)', function (int $rol) {
    $u = Personas::con($rol);
    $huella = hash('sha256', 'token-del-correo');
    DB::table('users')->where('id', $u->getKey())->update(['email_verification_token_hash' => $huella]);

    $r = $this->withToken(entrar($u)->json('token'))->getJson('/v1/profile')->assertOk();

    expect($r->json())->toHaveKey('email_verification_token')
        ->and($r->json('email_verification_token'))->toBeNull()
        ->and($r->getContent())->not->toContain($huella)
        ->and(User::find($u->getKey())->toJson())->not->toContain($huella);
})->with(['comprador' => 1, 'negocio' => 2, 'domiciliario' => 3, 'admin' => 4]);

/*
 * LA CLAVE PROVISIONAL, PARA TODOS LOS ROLES
 *
 * `must_change_password` nació sólo para el personal de un conjunto, y eso dejó
 * sin invitación a quien más la necesita: al dueño de un negocio dado de alta
 * desde el panel se le pone una clave provisional, entraba con ella, y la app
 * no tenía forma de saberlo —leía esta misma respuesta y la clave no venía—.
 *
 * Va SIEMPRE y no sólo cuando es `true`: una clave que aparece y desaparece
 * obliga a quien la lee a distinguir «no la tiene que cambiar» de «esta
 * respuesta no la trae», y las dos se leen igual de mal.
 */
it('el dueño de un negocio con clave provisional lo sabe al entrar', function () {
    $u = Personas::con(2);
    $u->forceFill(['must_change_password' => true])->save();

    entrar($u)->assertOk()->assertJsonPath('user.must_change_password', true);
});

it('quien ya puso la suya recibe la clave en false, no ausente', function (int $rol) {
    $u = Personas::con($rol);

    $r = entrar($u)->assertOk();

    expect($r->json('user'))->toHaveKey('must_change_password')
        ->and($r->json('user.must_change_password'))->toBeFalse();
})->with([1, 2, 3]);
