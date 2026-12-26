<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\User;
use App\Notifications\RestablecerContrasena;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Ayudar a entrar sin ver ni poner contraseñas, y bloquear clientes con motivo.

beforeEach(fn () => config(['audit.console' => true]));

function rastroDeUsuario(int $id, string $evento): ?object
{
    return DB::table('audit.audits_panel')->where('auditable_type', User::class)->where('auditable_id', $id)
        ->where('event', $evento)->orderByDesc('id')->first();
}

function usuarioConSegundoFactor(User $u): void
{
    DB::table('users')->where('id', $u->getKey())->update([
        'two_factor_secret' => encrypt('secreto'), 'two_factor_confirmed_at' => now(),
    ]);
}

it('Tecnología manda el enlace de recuperación y no ve la clave', function () {
    Notification::fake();
    $gestor = Personas::con(4, ['area' => 'calidad']);
    $admin = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs($admin);

    $this->postJson("/v1/admin/users/{$gestor->getKey()}/enlace-de-clave")->assertOk()
        ->assertJsonMissingPath('password');

    Notification::assertSentTo($gestor, RestablecerContrasena::class);
    expect((int) rastroDeUsuario($gestor->getKey(), 'enlace_de_clave')->user_id)->toBe($admin->getKey());
});

it('mandar el enlace o quitar el 2FA pide gestionar usuarios', function () {
    $gestor = Personas::con(4, ['area' => 'calidad']);
    usuarioConSegundoFactor($gestor);

    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia']));
    $this->postJson("/v1/admin/users/{$gestor->getKey()}/enlace-de-clave")->assertForbidden();
    $this->deleteJson("/v1/admin/users/{$gestor->getKey()}/segundo-factor", ['motivo' => 'Perdió el teléfono'])
        ->assertForbidden();

    expect(User::find($gestor->getKey())->tieneSegundoFactor())->toBeTrue();
});

it('se ve quién tiene 2FA y Tecnología lo quita con motivo, dejando rastro', function () {
    $gestor = Personas::con(4, ['area' => 'calidad']);
    usuarioConSegundoFactor($gestor);
    $admin = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs($admin);

    $fila = collect($this->getJson('/v1/admin/areas-members')->assertOk()->json())
        ->firstWhere('user_id', $gestor->getKey());
    expect($fila['two_factor'])->toBeTrue();
    $this->getJson("/v1/admin/users/{$gestor->getKey()}")->assertJsonPath('two_factor', true);

    $this->deleteJson("/v1/admin/users/{$gestor->getKey()}/segundo-factor")->assertStatus(422)
        ->assertJsonValidationErrors('motivo');
    $this->deleteJson("/v1/admin/users/{$gestor->getKey()}/segundo-factor", ['motivo' => 'Perdió el teléfono'])
        ->assertOk();

    expect(User::find($gestor->getKey())->tieneSegundoFactor())->toBeFalse();
    $rastro = rastroDeUsuario($gestor->getKey(), 'segundo_factor_quitado');
    expect(json_decode($rastro->new_values, true)['motivo'])->toBe('Perdió el teléfono');

    // El propio se quita en Mi cuenta, con la contraseña.
    usuarioConSegundoFactor($admin);
    $this->deleteJson("/v1/admin/users/{$admin->getKey()}/segundo-factor", ['motivo' => 'Me lo quito'])
        ->assertStatus(422);
});

it('la ficha muestra los aparatos del usuario y su versión de la app', function () {
    $cliente = Personas::con(1);
    DB::table('device_tokens')->insert([
        'user_id' => $cliente->getKey(), 'token' => 'tok-'.uniqid(), 'platform' => 'android',
        'app_version' => '3.2.1', 'last_seen_at' => now(),
    ]);
    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));

    $this->getJson("/v1/admin/users/{$cliente->getKey()}/aparatos")->assertOk()
        ->assertJsonPath('data.0.app_version', '3.2.1')->assertJsonPath('data.0.platform', 'android')
        ->assertJsonMissingPath('data.0.token');
});

it('Calidad y Operaciones bloquean a un cliente con motivo; Marketing no', function () {
    $cliente = Personas::con(1);

    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/bloqueo", ['bloquear' => true, 'motivo' => 'Abusa'])
        ->assertForbidden();

    $calidad = Personas::con(4, ['area' => 'calidad']);
    Sanctum::actingAs($calidad);
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/bloqueo", ['bloquear' => true])->assertStatus(422)
        ->assertJsonValidationErrors('motivo');
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/bloqueo", [
        'bloquear' => true, 'motivo' => 'Insulta a los domiciliarios',
    ])->assertOk();

    expect((int) DB::table('users')->where('id', $cliente->getKey())->value('status'))->toBe(0);
    $rastro = rastroDeUsuario($cliente->getKey(), 'cuenta_bloqueada');
    expect((int) $rastro->user_id)->toBe($calidad->getKey())
        ->and(json_decode($rastro->new_values, true)['motivo'])->toBe('Insulta a los domiciliarios');

    Sanctum::actingAs(Personas::con(4, ['area' => 'operaciones']));
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/bloqueo", [
        'bloquear' => false, 'motivo' => 'Se disculpó y pagó',
    ])->assertOk();
    expect((int) DB::table('users')->where('id', $cliente->getKey())->value('status'))->toBe(1);

    // A un gestor no se le bloquea desde aquí, y regalar domicilios sigue siendo de Tecnología.
    $gestor = Personas::con(4, ['area' => 'calidad']);
    $this->postJson("/v1/admin/users/{$gestor->getKey()}/bloqueo", ['bloquear' => true, 'motivo' => 'Prueba'])
        ->assertStatus(422);
    $this->postJson("/v1/admin/users/{$cliente->getKey()}/delivery-credits", ['cantidad' => 1, 'motivo' => 'x'])
        ->assertForbidden();
});

it('quien solo consulta en Calidad no bloquea', function () {
    $cliente = Personas::con(1);
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad', 'nivel' => Area::NIVEL_CONSULTA]));

    $this->postJson("/v1/admin/users/{$cliente->getKey()}/bloqueo", ['bloquear' => true, 'motivo' => 'Abusa mucho'])
        ->assertForbidden();
});
