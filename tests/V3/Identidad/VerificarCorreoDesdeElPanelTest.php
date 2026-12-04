<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function delPanelQueVerifica(string $nivel = Area::NIVEL_GESTOR): User
{
    $persona = Personas::con(4, ['nivel' => $nivel]);
    Sanctum::actingAs($persona);

    return $persona;
}

// Recién registrada desde la app: con su enlace vigente y sin confirmar nada.
function cuentaSinVerificar(string $email): array
{
    $cuenta = Personas::con(3);
    $token = Str::random(60);
    DB::table('users')->where('id', $cuenta->getKey())->update([
        'email' => $email, 'email_verified_at' => null, 'email_verified_by' => null,
        'email_verification_token_hash' => hash('sha256', $token),
        'email_verification_expires_at' => now()->addHour(),
    ]);

    return [$cuenta->fresh(), $token];
}

it('el panel da por bueno un correo que nunca se abrió y queda quién lo hizo', function () {
    $admin = delPanelQueVerifica();
    [$domi] = cuentaSinVerificar('v3-domi-prueba@vecipaya.test');

    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertOk();

    $domi->refresh();
    expect($domi->email_verified_at)->not->toBeNull()
        ->and($domi->email_verified_by)->toBe($admin->getKey())
        ->and($domi->email_verification_expires_at)->toBeNull();
});

it('quien abrió su propio enlace no queda marcado como manual', function () {
    [$domi, $token] = cuentaSinVerificar('v3-por-enlace@vecipaya.test');

    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    $domi->refresh();
    expect($domi->email_verified_at)->not->toBeNull()
        ->and($domi->email_verified_by)->toBeNull();
});

it('el listado distingue el correo dado por bueno del abierto, y el resumen los cuenta', function () {
    $admin = delPanelQueVerifica();
    [$aMano] = cuentaSinVerificar('v3-a-mano@verifica-panel.test');
    [, $token] = cuentaSinVerificar('v3-por-correo@verifica-panel.test');
    cuentaSinVerificar('v3-sin-nada@verifica-panel.test');

    $this->postJson("/v1/admin/users/{$aMano->getKey()}/verify-email")->assertOk();
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    $r = $this->getJson('/v1/admin/users?search=verifica-panel.test')->assertOk();
    $filas = collect($r->json('data'));
    $uno = $filas->firstWhere('email', 'v3-a-mano@verifica-panel.test');
    $dos = $filas->firstWhere('email', 'v3-por-correo@verifica-panel.test');

    expect($uno['email_verified_by'])->toBe($admin->getKey())
        ->and($uno['email_verified_by_name'])->toBe($admin->name)
        ->and($dos['email_verified_by'])->toBeNull()
        ->and($dos['email_verified_at'])->not->toBeNull()
        ->and($r->json('summary.aMano'))->toBe(1)
        ->and($r->json('summary.sinVerificar'))->toBe(1);
});

it('no sobrescribe una verificación que ya era buena', function () {
    delPanelQueVerifica();
    [$domi, $token] = cuentaSinVerificar('v3-ya-buena@vecipaya.test');
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertStatus(422);

    expect($domi->fresh()->email_verified_by)->toBeNull();
});

it('quien solo consulta ve el listado y no puede verificar correos', function () {
    delPanelQueVerifica(Area::NIVEL_CONSULTA);
    [$domi] = cuentaSinVerificar('v3-consulta@vecipaya.test');

    $this->getJson('/v1/admin/users')->assertOk();
    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertForbidden();

    expect($domi->fresh()->email_verified_at)->toBeNull();
});

it('un usuario que no existe responde 404', function () {
    delPanelQueVerifica();

    $this->postJson('/v1/admin/users/999999999/verify-email')->assertNotFound();
});

it('sin sesión no se verifica nada', function () {
    [$domi] = cuentaSinVerificar('v3-sin-sesion@vecipaya.test');

    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertUnauthorized();

    expect($domi->fresh()->email_verified_at)->toBeNull();
});

it('el domiciliario de prueba ya puede iniciar sesión', function () {
    delPanelQueVerifica();
    [$domi] = cuentaSinVerificar('v3-domi-login@vecipaya.test');
    $acceso = ['email' => 'v3-domi-login@vecipaya.test', 'password' => Personas::CLAVE];

    $this->postJson('/v1/login', $acceso)->assertForbidden();

    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertOk();

    $this->postJson('/v1/login', $acceso)->assertOk();
});

it('queda en la auditoría con su autor', function () {
    // El paquete no audita en consola y las pruebas corren en consola.
    config(['audit.console' => true]);
    $admin = delPanelQueVerifica();
    [$domi] = cuentaSinVerificar('v3-auditada@vecipaya.test');

    $this->postJson("/v1/admin/users/{$domi->getKey()}/verify-email")->assertOk();

    $rastro = collect($this->getJson('/v1/admin/audits?page=1&event=updated&days=1')->assertOk()->json('data'))
        ->first(fn ($a) => (int) $a['auditable_id'] === $domi->getKey() && $a['auditable_type'] === User::class);

    expect($rastro)->not->toBeNull()
        ->and($rastro['user_email'])->toBe($admin->email)
        ->and($rastro['new_values'])->toContain('email_verified_at');
});
