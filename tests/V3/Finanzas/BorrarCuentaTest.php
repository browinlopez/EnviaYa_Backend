<?php

declare(strict_types=1);

use App\Models\Operacion\LandingRequest;
use App\Models\User;
use App\Services\Identidad\BajaDeLaCuenta;
use App\Services\MediaService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

it('la baja borra lo que promete la web y deja el pedido sin dirección', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $vecino = $e->vecino->getKey();
    $comprador = DB::table('buyers')->where('user_id', $vecino)->value('id');
    $total = DB::table('sales')->where('id', $id)->value('total');

    DB::table('business_user_favorites')->insert(['user_id' => $vecino, 'business_id' => $e->negocio->id]);
    DB::table('business_reviews')->where('buyer_id', $comprador)->delete();
    DB::table('business_reviews')->insert(['business_id' => $e->negocio->id, 'buyer_id' => $comprador, 'qualification' => 4, 'comment' => 'Vivo al lado', 'status' => 1]);
    $rol = DB::table('user_roles')->where('user_id', $vecino)->value('role_id');
    $chat = DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $e->negocio->id, 'created_at' => now()]);
    $suyo = DB::table('messages')->insertGetId(['chat_id' => $chat, 'user_id' => $vecino, 'role_id' => $rol, 'content' => 'Mi número es 300']);
    $ajeno = DB::table('messages')->insertGetId(['chat_id' => $chat, 'user_id' => $e->dueno->getKey(), 'role_id' => $rol, 'content' => 'Listo vecino']);

    app(BajaDeLaCuenta::class)->anonimizar($e->vecino);

    $venta = DB::table('sale_addresses')->where('sale_id', $id)->first();
    $casa = DB::table('user_addresses')->where('user_id', $vecino)->first();
    $resena = DB::table('business_reviews')->where('buyer_id', $comprador)->first();
    expect(DB::table('business_user_favorites')->where('user_id', $vecino)->exists())->toBeFalse()
        ->and(DB::table('notifications')->where('user_id', $vecino)->exists())->toBeFalse()
        ->and($resena->comment)->toBeNull()->and((float) $resena->qualification)->toBe(4.0)
        ->and(DB::table('messages')->where('id', $suyo)->value('content'))->toBe(BajaDeLaCuenta::MENSAJE)
        ->and(DB::table('messages')->where('id', $ajeno)->value('content'))->toBe('Listo vecino')
        ->and($venta->address_line)->toBe(BajaDeLaCuenta::DIRECCION)
        ->and($venta->latitude)->toBeNull()->and($venta->recipient_phone)->toBeNull()
        ->and($casa->address)->toBe(BajaDeLaCuenta::DIRECCION)->and($casa->latitude)->toBeNull()
        ->and(DB::table('sales')->where('id', $id)->value('total'))->toBe($total);
});

it('la baja del domiciliario borra sus papeles y su recorrido, y conserva el contrato', function () {
    Storage::fake(MediaService::DISCO);
    $e = Pedidos::armar();
    $u = $e->domi->getKey();
    $c = Flota::domiId($e->domi);
    $media = fn (string $clave) => DB::table('media_files')->insertGetId([
        'entity_type' => 'usuarios', 'entity_id' => $u, 'type' => 'documentos', 'object_key' => $clave, 'is_primary' => false]);
    [$cedula, $contrato] = [$media('p/cedula.pdf'), $media('p/contrato.pdf')];
    Storage::disk(MediaService::DISCO)->put('p/cedula.pdf', 'x');
    Storage::disk(MediaService::DISCO)->put('p/contrato.pdf', 'x');
    DB::table('couriers')->where('id', $c)->update(['document' => '123', 'contract_media_id' => $contrato]);
    DB::table('courier_documents')->insert(['courier_id' => $c, 'type' => 'soat', 'media_id' => $cedula, 'status' => 1]);
    DB::table('courier_location_history')->insert(['courier_id' => $c, 'latitude' => 10.9, 'longitude' => -74.8, 'status' => 1]);

    app(BajaDeLaCuenta::class)->anonimizar($e->domi);

    expect(DB::table('courier_documents')->where('courier_id', $c)->exists())->toBeFalse()
        ->and(DB::table('courier_location_history')->where('courier_id', $c)->exists())->toBeFalse()
        ->and(DB::table('couriers')->where('id', $c)->value('document'))->toBeNull()
        ->and(DB::table('media_files')->where('entity_type', 'usuarios')->where('entity_id', $u)->pluck('id')->all())->toBe([$contrato]);
    Storage::disk(MediaService::DISCO)->assertMissing('p/cedula.pdf');
    Storage::disk(MediaService::DISCO)->assertExists('p/contrato.pdf');
});

it('la dirección de un pedido confirmado no se cambia ni se borra con la cuenta viva', function (array $cambio) {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    expect(fn () => DB::transaction(fn () => DB::table('sale_addresses')->where('sale_id', $id)->update($cambio)))
        ->toThrow(QueryException::class, 'Confirmed sale data is immutable');
})->with([
    'otra dirección' => [['address_line' => 'Calle 1']],
    'borrarla' => [['address_line' => BajaDeLaCuenta::DIRECCION, 'user_address_id' => null, 'complex_name' => null,
        'tower' => null, 'apartment' => null, 'latitude' => null, 'longitude' => null, 'recipient_name' => null, 'recipient_phone' => null]],
]);

it('el comando espera a que cierren los pedidos y luego atiende la solicitud', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $u = $e->vecino->getKey();
    $s = new LandingRequest;
    $s->forceFill(['code' => 'SOL-2099-00001', 'type' => 'eliminacion', 'state' => LandingRequest::NUEVA])->save();
    $orden = ['usuario' => $u, '--solicitud' => 'SOL-2099-00001', '--si' => true];

    $this->artisan('cuenta:eliminar', $orden)->expectsOutputToContain('sin terminar')->assertFailed();
    $this->artisan('cuenta:eliminar', ['usuario' => $e->domi->getKey(), '--si' => true])->assertFailed();
    Flota::entregar($e, $id, $e->domi);
    $this->artisan('cuenta:eliminar', $orden + ['--seco' => true])->assertSuccessful();
    expect(DB::table('users')->where('id', $u)->value('deleted_at'))->toBeNull();

    $this->artisan('cuenta:eliminar', $orden)->assertSuccessful();
    expect(DB::table('users')->where('id', $u)->value('name'))->toBe(BajaDeLaCuenta::NOMBRE)
        ->and($s->fresh()->state)->toBe(LandingRequest::ATENDIDA);
    $this->artisan('cuenta:eliminar', $orden)->assertFailed();
});

it('el repaso cuenta sin tocar y luego limpia las bajas de antes, no las cuentas vivas', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $viejo = $e->vecino->getKey();
    // Así quedaba una baja de antes: la cuenta cerrada y lo demás intacto.
    DB::table('users')->where('id', $viejo)->update(['name' => BajaDeLaCuenta::NOMBRE, 'phone' => null, 'status' => 0,
        'email' => "eliminada-{$viejo}@vecipaya.invalid", 'deleted_at' => '2026-12-10 10:00:00']);
    $baja = app(BajaDeLaCuenta::class);
    $direccion = fn () => DB::table('sale_addresses')->where('sale_id', $id)->value('address_line');

    expect($baja->dadasDeBaja())->toContain($viejo)->not->toContain($e->domi->getKey())
        ->and($baja->loQueQueda($viejo)['direcciones'])->toBe(2);

    // Con el pedido en camino se la salta: el domiciliario todavía necesita la dirección.
    $this->artisan('cuentas:repasar-bajas', ['--aplicar' => true, '--si' => true])->assertSuccessful();
    expect($direccion())->toBe('Casa azul, Calle 10 # 5-20');

    Flota::entregar($e, $id, $e->domi);
    $this->artisan('cuentas:repasar-bajas')->expectsOutputToContain('no se tocó nada')->assertSuccessful();
    expect($direccion())->toBe('Casa azul, Calle 10 # 5-20');

    $this->artisan('cuentas:repasar-bajas', ['--aplicar' => true, '--si' => true])->assertSuccessful();
    expect($direccion())->toBe(BajaDeLaCuenta::DIRECCION)
        ->and(array_sum($baja->loQueQueda($viejo)))->toBe(0)
        ->and((string) DB::table('users')->where('id', $viejo)->value('deleted_at'))->toStartWith('2026-12-10')
        ->and(DB::table('users')->where('id', $e->domi->getKey())->value('deleted_at'))->toBeNull();
});
