<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('borrar la cuenta la anonimiza y la cierra, y el historial del pedido se queda', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $vecino = $e->vecino;
    $vecino->createToken('app');
    DB::table('device_tokens')->insert(['user_id' => $vecino->getKey(), 'token' => 'tok-borrar', 'platform' => 'ios']);

    $this->actingAs($vecino, 'web')->delete('/profile', ['password' => Personas::CLAVE])->assertRedirect('/');

    $fila = DB::table('users')->where('id', $vecino->getKey())->first();
    expect($fila->name)->toBe(BajaDeLaCuenta::NOMBRE)
        ->and($fila->email)->toBe("eliminada-{$vecino->getKey()}@vecipaya.invalid")
        ->and($fila->phone)->toBeNull()->and((int) $fila->status)->toBe(0)->and($fila->deleted_at)->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $vecino->getKey())->where('tokenable_type', User::class)->exists())->toBeFalse()
        ->and(DB::table('device_tokens')->where('user_id', $vecino->getKey())->exists())->toBeFalse()
        ->and((int) DB::table('user_addresses')->where('user_id', $vecino->getKey())->value('status'))->toBe(0)
        ->and((int) DB::table('buyers')->where('user_id', $vecino->getKey())->value('status'))->toBe(0)
        ->and(DB::table('sales')->where('id', $id)->value('buyer_id'))->not->toBeNull();
    $this->assertGuest('web');

    // Con la cuenta cerrada no vuelve a entrar.
    $this->postJson('/v1/login', ['email' => $vecino->email, 'password' => Personas::CLAVE])->assertStatus(401);
});

it('sin la clave correcta no se borra nada', function () {
    $vecino = Personas::con(1);

    $this->actingAs($vecino, 'web')->delete('/profile', ['password' => 'otra-cosa'])
        ->assertSessionHasErrorsIn('userDeletion', 'password');

    expect(DB::table('users')->where('id', $vecino->getKey())->value('name'))->toBe($vecino->name)
        ->and((int) DB::table('users')->where('id', $vecino->getKey())->value('status'))->toBe(1);
});

it('el domiciliario y el dueño que se dan de baja dejan de operar', function () {
    $e = Pedidos::armar();

    $this->actingAs($e->domi, 'web')->delete('/profile', ['password' => Personas::CLAVE])->assertRedirect('/');
    $this->actingAs($e->dueno, 'web')->delete('/profile', ['password' => Personas::CLAVE])->assertRedirect('/');

    expect(DB::table('couriers')->where('user_id', $e->domi->getKey())->first(['status', 'is_available']))
        ->toEqual((object) ['status' => 0, 'is_available' => false])
        ->and(DB::table('business_memberships')->where('user_id', $e->dueno->getKey())->where('is_active', true)->exists())->toBeFalse();
});
