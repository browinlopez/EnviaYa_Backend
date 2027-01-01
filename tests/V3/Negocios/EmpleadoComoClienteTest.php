<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Services\AfiliacionPorUbicacion;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\ReglasDeDespacho;
use App\Services\VinculosDelRol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// ADR-011: administrador y domiciliario le compran a su tienda como clientes, sin cambiar de rol.
function administradorQueCompra(Pedidos $e): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Que Compra', 'email' => 'compra-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);

    return User::findOrFail($id);
}

function domiciliarioQueCompra(Pedidos $e): User
{
    Sanctum::actingAs($e->dueno);
    $id = test()->postJson('/v1/negocio/domiciliarios', [
        'name' => 'Domi Que Compra', 'document' => (string) random_int(10000000, 99999999),
        'phone' => '300'.random_int(1000000, 9999999), 'email' => 'domi-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123',
    ])->assertCreated()->json('domiciliary_id');

    return User::findOrFail(DB::table('couriers')->where('id', $id)->value('user_id'));
}

function cupoAlEmpleado(Pedidos $e, User $empleado, float $cupo, float $tope = 100000): void
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => $tope]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$empleado->getKey(), ['credit_limit' => $cupo])->assertOk();
}

/** @param array<string, mixed> $extra */
function compraDelEmpleado(Pedidos $e, User $empleado, int $arroces, array $extra = [], ?int $negocio = null)
{
    Sanctum::actingAs($empleado);

    // La app manda X-Negocio en todo: la compra lo ignora y no actúa como la tienda.
    return test()->postJson('/v1/mi-tienda/'.($negocio ?? $e->negocio->id).'/pedidos', $extra + [
        'methods_id' => 1,
        'products' => [Pedidos::unidades($e->arroz->product_id, $arroces)],
    ], ['Idempotency-Key' => (string) Str::uuid(), 'X-Negocio' => (string) $e->negocio->id]);
}

function deudaDe(Pedidos $e, User $persona): float
{
    return (float) DB::table('v_store_credit_balances')->where('business_id', $e->negocio->id)
        ->where('user_id', $persona->getKey())->value('balance');
}

it('al crear un administrador queda con ficha de comprador y afiliado como empleado, sin cambiar su rol', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);

    $afiliacion = BusinessUserAffiliation::where('business_id', $e->negocio->id)->where('user_id', $admin->getKey())->firstOrFail();
    expect(DB::table('buyers')->where('user_id', $admin->getKey())->exists())->toBeTrue()
        ->and($afiliacion->is_employee)->toBeTrue()
        ->and($afiliacion->address_id)->toBeNull()
        ->and(app(RolesDelUsuario::class)->rolDe((int) $admin->getKey()))->toBe(RolesDelUsuario::NEGOCIO)
        ->and(DB::table('user_roles')->where('user_id', $admin->getKey())->count())->toBe(0);
});

it('al dar de alta un domiciliario desde la tienda también, y sigue siendo domiciliario', function () {
    $e = Pedidos::armar();
    $domi = domiciliarioQueCompra($e);

    expect(DB::table('buyers')->where('user_id', $domi->getKey())->exists())->toBeTrue()
        ->and((bool) DB::table('business_customers')->where('business_id', $e->negocio->id)
            ->where('user_id', $domi->getKey())->value('is_employee'))->toBeTrue()
        ->and(app(RolesDelUsuario::class)->rolDe((int) $domi->getKey()))->toBe(RolesDelUsuario::DOMICILIARIO);
});

it('el empleado pide para recoger en su tienda, sin domicilio, y la tienda lo ve como de empleado', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);

    Sanctum::actingAs($admin);
    $this->getJson('/v1/mi-tienda')->assertOk()
        ->assertJsonPath('data.0.negocio_id', $e->negocio->id)
        ->assertJsonPath('data.0.rol', 'administrador');
    $this->getJson("/v1/mi-tienda/{$e->negocio->id}/catalogo")->assertOk()->assertJsonPath('is_affiliated', true);
    $this->postJson("/v1/mi-tienda/{$e->negocio->id}/cotizar", [
        'products' => [Pedidos::unidades($e->arroz->product_id, 2)], 'address_id' => $e->direccion->id,
    ])->assertOk()->assertJsonPath('domicilio', 0)->assertJsonPath('total', 7000);

    // Aunque mande dirección y domicilio, se guarda para recoger y a su nombre.
    $id = (int) compraDelEmpleado($e, $admin, 2, ['pickup' => false, 'address_id' => $e->direccion->id, 'user_id' => $e->vecino->getKey()])
        ->assertCreated()->json('order.order_id');

    $venta = DB::table('sales')->where('id', $id)->first();
    expect($venta->fulfillment_type)->toBe('pickup')
        ->and((float) $venta->delivery_fee)->toBe(0.0)
        ->and((bool) $venta->is_employee_purchase)->toBeTrue()
        ->and((int) DB::table('buyers')->where('id', $venta->buyer_id)->value('user_id'))->toBe((int) $admin->getKey());

    Sanctum::actingAs($e->dueno);
    $pedido = collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
    expect($pedido['pedido_de_empleado'])->toBeTrue();

    Sanctum::actingAs($admin);
    $this->getJson("/v1/mi-tienda/{$e->negocio->id}/pedidos")->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.order_id', $id);
});

it('no le compra a otra tienda, y quien no es del equipo no tiene tienda', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);
    $otra = Tiendas::crear();

    compraDelEmpleado($e, $admin, 1, [], (int) $otra->id)->assertForbidden()->assertJsonPath('reason', 'no_es_empleado');
    Sanctum::actingAs($admin);
    $this->getJson("/v1/mi-tienda/{$otra->id}/catalogo")->assertForbidden();
    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/mi-tienda')->assertOk()->assertJsonCount(0, 'data');
});

it('el fiado del empleado respeta su cupo y el tope de la tienda', function () {
    $e = Pedidos::armar();
    $domi = domiciliarioQueCompra($e);
    cupoAlEmpleado($e, $domi, 5000);

    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$domi->getKey(), ['credit_limit' => 200000])->assertStatus(422);

    compraDelEmpleado($e, $domi, 2, ['methods_id' => 7])->assertStatus(422);
    compraDelEmpleado($e, $domi, 1, ['methods_id' => 7])->assertCreated();

    expect(deudaDe($e, $domi))->toBe(3500.0);
});

it('al sacarlo del equipo ya no compra, pero la tienda sigue viendo lo que debe', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);
    cupoAlEmpleado($e, $admin, 10000);
    compraDelEmpleado($e, $admin, 1, ['methods_id' => 7])->assertCreated();

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/equipo/{$admin->getKey()}", ['tiendas' => []])->assertOk();

    compraDelEmpleado($e, $admin, 1)->assertForbidden();
    expect(deudaDe($e, $admin))->toBe(3500.0)
        ->and((bool) DB::table('business_customers')->where('business_id', $e->negocio->id)
            ->where('user_id', $admin->getKey())->value('is_employee'))->toBeFalse();

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/equipo/{$admin->getKey()}/cliente")->assertOk()
        ->assertJsonPath('data.es_empleado', false)
        ->assertJsonPath('data.debe', 3500)
        ->assertJsonPath('data.compras.0.fiado', true)
        ->assertJsonPath('data.compras.0.pedido_de_empleado', true);
});

it('la ficha del domiciliario trae sus compras del Mostrador, su cupo y sus abonos', function () {
    $e = Pedidos::armar();
    $domi = domiciliarioQueCompra($e);
    cupoAlEmpleado($e, $domi, 20000);
    $courier = (int) DB::table('couriers')->where('user_id', $domi->getKey())->value('id');

    Sanctum::actingAs($e->dueno);
    $venta = (int) $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2]],
        'forma_de_pago' => 'fiado',
        'cliente_id' => $domi->getKey(),
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    $this->postJson('/v1/negocio/creditos/'.$domi->getKey().'/abonos', ['amount' => 2000, 'como_pago' => 'efectivo'],
        ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $clientes = collect($this->getJson('/v1/negocio/creditos')->assertOk()->json('clientes'));
    expect($clientes->firstWhere('user_id', $domi->getKey())['es_empleado'])->toBeTrue()
        ->and($clientes->firstWhere('user_id', $e->vecino->getKey()))->toBeNull();

    $this->getJson("/v1/negocio/domiciliarios/{$courier}/cliente")->assertOk()
        ->assertJsonPath('data.rol', 'domiciliario')
        ->assertJsonPath('data.cupo.limite', 20000)
        ->assertJsonPath('data.debe', 5000)
        ->assertJsonPath('data.compras.0.id', $venta)
        ->assertJsonPath('data.compras.0.origen', 'mostrador')
        ->assertJsonPath('data.abonos.0.valor', -2000)
        ->assertJsonCount(2, 'data.movimientos');
});

it('quitar de los clientes a un empleado activo se niega con palabras', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);

    Sanctum::actingAs($e->dueno);
    $this->deleteJson('/v1/negocio/clientes/'.$admin->getKey())->assertStatus(422);
    expect(BusinessUserAffiliation::where('business_id', $e->negocio->id)->where('user_id', $admin->getKey())->exists())->toBeTrue();
});

it('la afiliación de empleado no cuenta para el tope de tres por tipo', function () {
    $persona = Tiendas::cuenta('Domi Vecina');
    $tiendas = collect(range(1, 4))->map(fn () => Tiendas::crear());
    BusinessUserAffiliation::create(['business_id' => $tiendas[0]->id, 'user_id' => $persona->getKey(), 'is_employee' => true]);
    BusinessUserAffiliation::create(['business_id' => $tiendas[1]->id, 'user_id' => $persona->getKey()]);
    BusinessUserAffiliation::create(['business_id' => $tiendas[2]->id, 'user_id' => $persona->getKey()]);

    $ubicacion = app(AfiliacionPorUbicacion::class);
    expect($ubicacion->decidir((int) $persona->getKey(), $tiendas[3], null, true))->toBe(['address_id' => null]);

    DB::table('business_customers')->where('business_id', $tiendas[0]->id)->update(['is_employee' => false]);
    expect($ubicacion->decidir((int) $persona->getKey(), $tiendas[3], null, true))
        ->toHaveKey('reason', AfiliacionPorUbicacion::TOPE_POR_TIPO);
});

it('un domiciliario nunca queda asignado a su propio pedido', function () {
    $e = Pedidos::armar();
    app(VinculosDelRol::class)->crearPerfilSiFalta((int) $e->domi->getKey(), RolesDelUsuario::COMPRADOR);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    DB::table('sales')->where('id', $id)->update(['buyer_id' => DB::table('buyers')->where('user_id', $e->domi->getKey())->value('id')]);

    $no = app(ReglasDeDespacho::class)->impedimento(OrdersSales::findOrFail($id), Domiciliary::where('user_id', $e->domi->getKey())->firstOrFail());

    expect($no['reason'] ?? null)->toBe('es_su_pedido');
});

it('el comando pone como clientes a los empleados de antes y se puede repetir', function () {
    $e = Pedidos::armar();
    $persona = Tiendas::cuenta('Administradora de antes');
    DB::table('business_memberships')->insert([
        'business_id' => $e->negocio->id, 'user_id' => $persona->getKey(),
        'role_id' => app(RolesDelUsuario::class)->idDelRol('business', 'manager'), 'is_active' => true,
    ]);

    $this->artisan('equipo:empleados-como-clientes')->assertSuccessful();
    $this->artisan('equipo:empleados-como-clientes')->assertSuccessful();

    expect(DB::table('business_customers')->where('user_id', $persona->getKey())->where('is_employee', true)->count())->toBe(1)
        ->and(DB::table('buyers')->where('user_id', $persona->getKey())->count())->toBe(1)
        // El domiciliario que las pruebas vinculan a mano también queda, y el vecino no.
        ->and(DB::table('business_customers')->where('user_id', $e->domi->getKey())->value('is_employee'))->toBeTrue()
        ->and(DB::table('business_customers')->where('user_id', $e->vecino->getKey())->exists())->toBeFalse();
});

it('el pedido de un cliente de siempre no sale como de empleado', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->dueno);
    $pedido = collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
    expect($pedido['pedido_de_empleado'])->toBeFalse()
        ->and((bool) DB::table('sales')->where('id', $id)->value('is_employee_purchase'))->toBeFalse();
});

it('con la regla de la preorden el empleado igual pide, porque lo recoge él mismo', function () {
    $e = Pedidos::armar();
    $admin = administradorQueCompra($e);
    config(['pedidos.solo_con_preorden' => true]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(409);
    compraDelEmpleado($e, $admin, 1)->assertCreated();
});
