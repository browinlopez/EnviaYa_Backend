<?php

declare(strict_types=1);

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

// El `user_id` del cuerpo bastaba para pedir a nombre de otro comprador y a su dirección guardada.

function otroCompradorConDireccion(): array
{
    $otro = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert([
        'user_id' => $otro->user_id, 'qualification' => 0, 'belongs_to_complex' => 0, 'state' => 1,
    ]);
    $direccion = (int) DB::table('user_address')->insertGetId([
        'user_id' => $otro->user_id, 'address' => 'Calle ajena # 9-9', 'state' => 1,
    ]);

    return [$otro, $direccion];
}

it('no deja pedir a nombre de otro comprador ni crea nada', function () {
    $e = escenarioPedido();
    [$otro, $suDireccion] = otroCompradorConDireccion();

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, [
        'user_id' => $otro->user_id, 'address_id' => $suDireccion,
    ]))->assertForbidden()->assertJsonPath('message', 'Esa cuenta no es tuya.');

    expect(DB::table('orderssales')->count())->toBe(0);
});

it('el rechazo no gasta la clave de idempotencia y el pedido propio sigue entrando', function () {
    $e = escenarioPedido();
    [$otro] = otroCompradorConDireccion();
    $clave = ['Idempotency-Key' => (string) Str::uuid()];

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['user_id' => $otro->user_id]), $clave)
        ->assertForbidden();

    $r = $this->postJson('/v1/orders/orders', cuerpoPedido($e), $clave)->assertCreated();

    expect(DB::table('orderssales')->count())->toBe(1)
        ->and((int) DB::table('orderssales')->value('buyer_id'))->toBe((int) $e['buyerId'])
        ->and($r->json())->toHaveKey('order');
});

it('con su propia cuenta no se puede usar la dirección de otro', function () {
    $e = escenarioPedido();
    [, $suDireccion] = otroCompradorConDireccion();

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['address_id' => $suDireccion]))
        ->assertNotFound();

    expect(DB::table('orderssales')->count())->toBe(0);
});

it('el equipo interno conserva su alcance', function () {
    $e = escenarioPedido();
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create(['rol' => 4]));

    $this->postJson('/v1/orders/orders', cuerpoPedido($e))->assertCreated();
});
