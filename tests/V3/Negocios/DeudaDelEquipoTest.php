<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// «Lo que te debe tu equipo»: administradores y domiciliarios, con quien ya salió y todavía debe.
function adminDelEquipo(Pedidos $e, string $nombre, array $permisos = []): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => $nombre, 'email' => 'deuda-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    if ($permisos !== []) {
        test()->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => $permisos])->assertOk();
    }

    return User::findOrFail($id);
}

function domiDelEquipo(Pedidos $e, string $nombre): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/domiciliarios', [
        'name' => $nombre, 'document' => (string) random_int(10000000, 99999999),
        'phone' => '300'.random_int(1000000, 9999999), 'email' => 'deuda-domi-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123',
    ])->assertCreated()->json('domiciliary_id');
}

// Le fía desde el Mostrador: cada arroz vale 3.500.
function fiarle(Pedidos $e, int $userId, int $arroces, float $cupo = 50000): void
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 500000]);
    Sanctum::actingAs($e->dueno);
    test()->putJson("/v1/negocio/creditos/{$userId}", ['credit_limit' => $cupo])->assertOk();
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => $arroces]],
        'forma_de_pago' => 'fiado', 'cliente_id' => $userId,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
}

it('trae a todo el equipo, de quien más debe a quien menos, con el total arriba', function () {
    $e = Pedidos::armar();
    $ana = adminDelEquipo($e, 'Ana Admin');
    $courier = domiDelEquipo($e, 'Beto Domi');
    $beto = (int) DB::table('couriers')->where('id', $courier)->value('user_id');
    fiarle($e, (int) $ana->getKey(), 1, 10000);
    fiarle($e, $beto, 2);
    // Un cliente de siempre que debe no es del equipo.
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    fiarle($e, (int) $e->vecino->getKey(), 3);

    Sanctum::actingAs($e->dueno);
    $r = $this->getJson('/v1/negocio/creditos/equipo')->assertOk();
    $personas = collect($r->json('data.personas'));

    expect($r->json('data.total'))->toEqual(10500)
        ->and($personas->pluck('user_id')->take(2)->all())->toBe([$beto, (int) $ana->getKey()])
        ->and($personas->firstWhere('user_id', $e->vecino->getKey()))->toBeNull()
        // El domiciliario de la tienda sin cupo también sale, con cero.
        ->and($personas->firstWhere('user_id', $e->domi->getKey()))->toMatchArray([
            'rol' => 'domiciliario', 'sigue_en_equipo' => true, 'debe' => 0, 'limite' => 0,
        ]);
    expect($personas->firstWhere('user_id', $ana->getKey()))->toMatchArray([
        'name' => 'Ana Admin', 'rol' => 'administrador', 'sigue_en_equipo' => true,
        'domiciliario_id' => null, 'debe' => 3500, 'limite' => 10000, 'disponible' => 6500,
    ])->and($personas->firstWhere('user_id', $beto)['domiciliario_id'])->toBe($courier);
});

it('quien salió del equipo sale si todavía debe, y no si ya no debe nada', function () {
    $e = Pedidos::armar();
    $debe = adminDelEquipo($e, 'Admin Que Debe');
    $limpio = adminDelEquipo($e, 'Admin Sin Deuda');
    $courier = domiDelEquipo($e, 'Domi Que Se Fue');
    $domi = (int) DB::table('couriers')->where('id', $courier)->value('user_id');
    fiarle($e, (int) $debe->getKey(), 2);
    fiarle($e, $domi, 1);

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/equipo/{$debe->getKey()}", ['tiendas' => []])->assertOk();
    $this->putJson("/v1/negocio/equipo/{$limpio->getKey()}", ['tiendas' => []])->assertOk();
    $this->deleteJson("/v1/negocio/domiciliarios/{$courier}")->assertOk();

    $personas = collect($this->getJson('/v1/negocio/creditos/equipo')->assertOk()->json('data.personas'));

    expect($personas->firstWhere('user_id', $debe->getKey()))->toMatchArray(['rol' => 'administrador', 'sigue_en_equipo' => false, 'debe' => 7000])
        ->and($personas->firstWhere('user_id', $domi))->toMatchArray(['rol' => 'domiciliario', 'sigue_en_equipo' => false, 'domiciliario_id' => $courier])
        ->and($personas->firstWhere('user_id', $limpio->getKey()))->toBeNull();
});

it('el administrador la ve solo si tiene el permiso del fiado, y nunca la de otra tienda', function () {
    $e = Pedidos::armar();
    $conFiado = adminDelEquipo($e, 'Admin Con Fiado', ['fiado']);
    $sinFiado = adminDelEquipo($e, 'Admin Sin Fiado', ['pedidos']);
    fiarle($e, (int) $sinFiado->getKey(), 1);

    Sanctum::actingAs($sinFiado);
    $this->getJson('/v1/negocio/creditos/equipo')->assertForbidden()->assertJsonPath('permiso', 'fiado');

    Sanctum::actingAs($conFiado);
    $personas = collect($this->getJson('/v1/negocio/creditos/equipo')->assertOk()->json('data.personas'));
    expect($personas->firstWhere('user_id', $sinFiado->getKey())['debe'])->toEqual(3500);

    $otra = Pedidos::armar();
    Sanctum::actingAs($otra->dueno);
    expect(collect($this->getJson('/v1/negocio/creditos/equipo')->assertOk()->json('data.personas'))
        ->firstWhere('user_id', $sinFiado->getKey()))->toBeNull();
});
