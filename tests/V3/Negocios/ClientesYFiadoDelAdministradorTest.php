<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2027-01-02): el administrador ve justo lo que el dueño le da.

/** @param list<string> $permisos */
function administradorCon(Pedidos $e, array $permisos): User
{
    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Sofía Admin', 'email' => 'sofia-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    test()->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => $permisos])->assertOk();

    $admin = User::findOrFail($id);
    Sanctum::actingAs($admin);

    return $admin;
}

// El vecino es cliente, tiene $20.000 de cupo y debe $14.000.
function clienteQueDebe(): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();

    return $e;
}

/** @return array<string, string> */
function comoLaTiendaDe(Pedidos $e): array
{
    return ['X-Negocio' => (string) $e->negocio->id];
}

it('con «Clientes» ve sus clientes de verdad, pero sin las cifras del fiado', function () {
    $e = clienteQueDebe();
    administradorCon($e, ['clientes']);
    $cab = comoLaTiendaDe($e);

    $afiliados = $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers', [], $cab)->assertOk();
    expect(array_column($afiliados->json('affiliations.*.user'), 'user_id'))->toContain((int) $e->vecino->getKey());

    $lista = $this->getJson('/v1/negocio/creditos', $cab)->assertOk();
    expect($lista->json('resumen'))->toBeNull()
        ->and($lista->json('clientes.0.user_id'))->toBe((int) $e->vecino->getKey())
        ->and($lista->json('clientes.0'))->not->toHaveKeys(['limite', 'usado', 'disponible']);

    $this->getJson('/v1/businesses/affiliations/searchBusinesses?phone=3000000000', $cab)
        ->assertNotFound();
    $this->getJson('/v1/negocio/resenas', $cab)->assertOk();

    $vecino = $e->vecino->getKey();
    $this->getJson("/v1/negocio/creditos/{$vecino}/movimientos", $cab)->assertForbidden()->assertJsonPath('permiso', 'fiado');
    $this->postJson("/v1/negocio/creditos/{$vecino}/abonos", ['amount' => 1000], $cab + ['Idempotency-Key' => (string) Str::uuid()])
        ->assertForbidden()->assertJsonPath('code', 'sin_permiso');
});

it('con «Fiado» ve lo que le deben y registra abonos; el cupo sigue siendo del dueño', function () {
    $e = clienteQueDebe();
    administradorCon($e, ['fiado']);
    $cab = comoLaTiendaDe($e);
    $vecino = $e->vecino->getKey();

    $lista = $this->getJson('/v1/negocio/creditos', $cab)->assertOk();
    expect($lista->json('resumen.habilitado'))->toBeTrue()
        ->and((float) $lista->json('clientes.0.usado'))->toBe(14000.0)
        ->and((float) $lista->json('clientes.0.limite'))->toBe(20000.0);

    $this->getJson("/v1/negocio/creditos/{$vecino}/movimientos", $cab)->assertOk();
    $this->postJson("/v1/negocio/creditos/{$vecino}/abonos", ['amount' => 4000, 'payment_method_id' => 1],
        $cab + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->putJson("/v1/negocio/creditos/{$vecino}", ['credit_limit' => 50000], $cab)
        ->assertForbidden()->assertJsonPath('code', 'solo_dueno');

    // Sin «Clientes» no hay lista de la app, ni agregar, ni reseñas.
    $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers', [], $cab)
        ->assertForbidden()->assertJsonPath('permiso', 'clientes');
    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', ['user_id' => $vecino], $cab)
        ->assertForbidden()->assertJsonPath('permiso', 'clientes');
    $this->getJson('/v1/businesses/affiliations/searchBusinesses?phone=3000000000', $cab)
        ->assertForbidden()->assertJsonPath('permiso', 'clientes');
    $this->getJson('/v1/negocio/resenas', $cab)->assertForbidden()->assertJsonPath('permiso', 'clientes');
    expect(BusinessUserAffiliation::where('business_id', $e->negocio->id)->where('user_id', $vecino)->exists())->toBeTrue();
});

it('en /negocio/me las reseñas se encienden y apagan con «Clientes»', function () {
    $e = Pedidos::armar();
    administradorCon($e, ['fiado']);
    $me = $this->getJson('/v1/negocio/me', comoLaTiendaDe($e))->assertOk();
    expect($me->json('permissions.resenas.view'))->toBeFalse()
        ->and($me->json('permissions.clientes.view'))->toBeFalse()
        ->and($me->json('permissions.creditos.view'))->toBeTrue();
});

it('en el Mostrador sin «Fiado» no aparece el fiado y no se puede fiar', function () {
    $e = clienteQueDebe();
    administradorCon($e, ['mostrador']);
    $cab = comoLaTiendaDe($e);

    $formas = array_column($this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago', $cab)->assertOk()->json('data'), 'forma');
    expect($formas)->toContain('efectivo')->not->toContain('fiado');

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'fiado', 'cliente_id' => $e->vecino->getKey(),
    ], $cab + ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422)->assertJsonPath('code', 'forma_apagada');

    // Con «Fiado» también, el Mostrador fía como el dueño.
    Sanctum::actingAs($e->dueno);
    $admin = User::where('name', 'Sofía Admin')->latest('id')->firstOrFail();
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['mostrador', 'fiado']])->assertOk();
    Sanctum::actingAs($admin);
    $formas = array_column($this->getJson('/v1/negocio/ventas-mostrador/formas-de-pago', $cab)->assertOk()->json('data'), 'forma');
    expect($formas)->toContain('fiado');
});

it('las rutas de productos de la app abren con «Productos» y no sin él', function () {
    $e = Pedidos::armar();
    administradorCon($e, ['productos']);
    $cab = comoLaTiendaDe($e);
    $this->getJson('/v1/product/schema', $cab)->assertOk();
    $this->postJson('/v1/product/index', [], $cab)->assertOk();

    Sanctum::actingAs($e->dueno);
    $admin = User::where('name', 'Sofía Admin')->latest('id')->firstOrFail();
    $this->putJson("/v1/negocio/equipo/{$admin->id}/permisos", ['permisos' => ['mostrador']])->assertOk();
    Sanctum::actingAs($admin);
    $this->getJson('/v1/product/schema', $cab)->assertForbidden()->assertJsonPath('permiso', 'productos');
    $this->postJson('/v1/product/index', [], $cab)->assertForbidden()->assertJsonPath('permiso', 'productos');
});

it('el dueño sigue igual y, con el fiado apagado por VeciPa’Ya, ve sus clientes sin cifras', function () {
    $e = clienteQueDebe();
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers')->assertOk();
    expect((float) $this->getJson('/v1/negocio/creditos')->assertOk()->json('clientes.0.usado'))->toBe(14000.0);

    DB::table('business_disabled_modules')->insert(['business_id' => $e->negocio->id, 'module' => 'creditos']);
    $lista = $this->getJson('/v1/negocio/creditos')->assertOk();
    expect($lista->json('resumen'))->toBeNull()
        ->and($lista->json('clientes.0'))->not->toHaveKey('usado');
    $this->getJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/movimientos')->assertForbidden()
        ->assertJsonPath('code', 'modulo_apagado');
});
