<?php

declare(strict_types=1);

use App\Models\DeviceToken;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// `/v1/devices`: sin el teléfono registrado, ningún aviso llega con la app cerrada.
function telefonosDe(string $token)
{
    return DB::table('device_tokens')->where('token', $token)->get();
}

it('la app registra su teléfono y repetirlo no duplica la fila', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->postJson('/v1/devices', ['token' => 'tok-abc-v3', 'platform' => 'android'])->assertOk();
    $this->postJson('/v1/devices', ['token' => 'tok-abc-v3', 'platform' => 'android', 'app_version' => '2.4.1'])->assertOk();

    expect(telefonosDe('tok-abc-v3'))->toHaveCount(1)
        ->and(telefonosDe('tok-abc-v3')->first()->app_version)->toBe('2.4.1');
});

it('pide token y una plataforma conocida', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->postJson('/v1/devices', ['platform' => 'android'])->assertUnprocessable()->assertJsonValidationErrors('token');
    $this->postJson('/v1/devices', ['token' => 'tok-x-v3', 'platform' => 'nokia'])->assertUnprocessable()
        ->assertJsonValidationErrors('platform');
    expect(telefonosDe('tok-x-v3'))->toHaveCount(0);
});

it('sin sesión no se registra ni se retira nada', function () {
    $this->postJson('/v1/devices', ['token' => 'tok-anon-v3', 'platform' => 'android'])->assertUnauthorized();
    $this->deleteJson('/v1/devices', ['token' => 'tok-anon-v3'])->assertUnauthorized();

    expect(telefonosDe('tok-anon-v3'))->toHaveCount(0);
});

it('un teléfono que cambia de dueño deja de ser del anterior', function () {
    $antiguo = Personas::con(1);
    $nuevo = Personas::con(1);

    Sanctum::actingAs($antiguo);
    $this->postJson('/v1/devices', ['token' => 'tok-xyz-v3', 'platform' => 'ios'])->assertOk();
    Sanctum::actingAs($nuevo);
    $this->postJson('/v1/devices', ['token' => 'tok-xyz-v3', 'platform' => 'ios'])->assertOk();

    expect(telefonosDe('tok-xyz-v3'))->toHaveCount(1)
        ->and((int) telefonosDe('tok-xyz-v3')->first()->user_id)->toBe($nuevo->getKey());
});

it('registrarse revive un token que se había dado por muerto', function () {
    $yo = Personas::con(1);
    DeviceToken::create(['user_id' => $yo->getKey(), 'token' => 'tok-revive-v3', 'platform' => 'android'])
        ->update(['failed_at' => now()->subDay(), 'fail_reason' => 'UNREGISTERED']);

    Sanctum::actingAs($yo);
    $this->postJson('/v1/devices', ['token' => 'tok-revive-v3', 'platform' => 'android'])->assertOk();

    expect(telefonosDe('tok-revive-v3')->first())->failed_at->toBeNull()->fail_reason->toBeNull()
        ->and(DeviceToken::vivos()->where('token', 'tok-revive-v3')->exists())->toBeTrue();
});

it('cerrar sesión retira el teléfono sin marcarlo como fallido', function () {
    $yo = Personas::con(1);
    DeviceToken::create(['user_id' => $yo->getKey(), 'token' => 'tok-fuera-v3', 'platform' => 'android']);

    Sanctum::actingAs($yo);
    $this->deleteJson('/v1/devices', ['token' => 'tok-fuera-v3'])->assertOk();

    expect(telefonosDe('tok-fuera-v3'))->toHaveCount(0);
});

it('nadie puede retirar el teléfono de otro, y la respuesta no lo delata', function () {
    $dueno = Personas::con(1);
    DeviceToken::create(['user_id' => $dueno->getKey(), 'token' => 'tok-ajeno-v3', 'platform' => 'android']);

    Sanctum::actingAs(Personas::con(1));
    $this->deleteJson('/v1/devices', ['token' => 'tok-ajeno-v3'])->assertOk();

    expect(telefonosDe('tok-ajeno-v3'))->toHaveCount(1);
});
