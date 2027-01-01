<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\Pqrs;
use App\Models\User;
use App\Queries\ChatsDelPanel;
use App\Services\PinDeEntrega;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Lo que el panel decía mal: roles, devoluciones del fiado, cajas sin contar y responsables.

function administradoraDelEquipo(User $dueno, int $negocio): User
{
    Sanctum::actingAs($dueno);
    $id = test()->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Equipo', 'email' => 'equipo-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$negocio],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);

    return User::findOrFail($id);
}

it('la administradora de una tienda no sale como dueña: se marca, se cuenta y se filtra aparte', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradoraDelEquipo($dueno, (int) $negocio->id);
    Sanctum::actingAs(Personas::con(4));

    $filas = collect($this->getJson('/v1/admin/users?per_page=100&search=Admin Equipo')->assertOk()->json('data'));
    $fila = $filas->firstWhere('user_id', $admin->getKey());
    expect($fila['rol'])->toBe(2)->and($fila['administra_tienda'])->toBeTrue();

    $this->getJson('/v1/admin/users/'.$dueno->getKey())->assertOk()->assertJsonPath('administra_tienda', false);

    $r = $this->getJson('/v1/admin/users?per_page=100&rol=administrador_tienda')->assertOk();
    expect(collect($r->json('data'))->pluck('user_id')->all())->toContain($admin->getKey())
        ->not->toContain($dueno->getKey())
        ->and($r->json('summary.administradoresDeTienda'))->toBe($r->json('summary.total'))
        ->and($r->json('summary.tenderos'))->toBe(0);

    $duenos = collect($this->getJson('/v1/admin/users?per_page=100&rol=2')->assertOk()->json('data'))->pluck('user_id')->all();
    expect($duenos)->toContain($dueno->getKey())->not->toContain($admin->getKey());
});

it('en Conversaciones la administradora de la tienda también se dice aparte', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $admin = administradoraDelEquipo($dueno, (int) $negocio->id);
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);
    $chat = $this->postJson('/v1/chats/send-message', ['recipient_id' => $admin->getKey(), 'content' => 'Hola'])
        ->assertCreated()->json('chat_id');

    Sanctum::actingAs(Personas::con(4));
    $participantes = collect(collect($this->getJson('/v1/admin/chats')->assertOk()->json())
        ->firstWhere('chat_id', $chat)['participants']);
    expect($participantes->firstWhere('user_id', $admin->getKey())['administra_tienda'])->toBeTrue()
        ->and($participantes->firstWhere('user_id', $vecino->getKey())['administra_tienda'])->toBeFalse();
});

it('la devolución que rebajó el fiado no suma como plata devuelta y se dice aparte', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $pedido, 2)->assertOk();
    $e->mover($e->dueno, $pedido, 4, ['pin' => PinDeEntrega::de($pedido)])->assertOk();
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->assertJsonPath('data.como_va', 'rebajada_del_fiado');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson('/v1/admin/payments/devoluciones?page=1&business_id='.$e->negocio->id)->assertOk();
    expect((float) $r->json('data.0.del_fiado'))->toBe(3500.0)
        ->and($r->json('summary.del_fiado'))->toEqual(3500)
        ->and($r->json('summary.devuelto'))->toEqual(0);

    $this->getJson('/v1/admin/payments/devoluciones?page=1&destino=fiado&business_id='.$e->negocio->id)
        ->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/v1/admin/payments/devoluciones?page=1&destino=medio_original&business_id='.$e->negocio->id)
        ->assertOk()->assertJsonCount(0, 'data');
});

it('la caja del Mostrador que se cerró sola no dice que alguien la contó', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $vender = fn () => $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $vender();
    Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'America/Bogota'));
    $vender();

    Sanctum::actingAs(Personas::con(4));
    $ayer = collect($this->getJson('/v1/admin/tiendas/cajas?business_id='.$negocio->id)->assertOk()->json('data'))
        ->firstWhere('closed_at', '!=', null);
    expect($ayer['cerrada_sola'])->toBeTrue()
        ->and($ayer['contado'])->toBeNull()
        ->and($ayer['diferencia'])->toBeNull()
        ->and($ayer['cerro'])->toBeNull()
        ->and($ayer['esperado'])->toEqual(3500);
});

it('Registros dice el nombre del responsable y no su número', function () {
    $admin = Personas::con(4);
    $ana = Personas::con(4);
    $ana->update(['name' => 'Ana Calidad']);
    DB::table('audit.audits')->insert([
        'user_type' => User::class, 'user_id' => $admin->getKey(), 'event' => 'updated',
        'auditable_type' => Pqrs::class, 'auditable_id' => 1,
        'old_values' => json_encode(['assigned_to' => null, 'status' => 0]),
        'new_values' => json_encode(['assigned_to' => $ana->getKey(), 'updated_by' => $admin->getKey(), 'status' => 1]),
    ]);
    Sanctum::actingAs($admin);

    $fila = collect($this->getJson('/v1/admin/audits?page=1&tipo=Pqrs&registro=1')->assertOk()->json('data'))->first();
    expect(json_decode($fila['new_values'], true))->toEqual([
        'assigned_to' => $ana->name, 'updated_by' => $admin->name, 'status' => 1,
    ])->and(json_decode($fila['old_values'], true))->toEqual(['assigned_to' => null, 'status' => 0]);
});

it('el incidente guarda la hora que se escribió en Colombia, venga en UTC o sin zona', function () {
    Sanctum::actingAs(Personas::con(4));
    // Las 6:42 p. m. en Colombia: el panel las manda como 23:42 en UTC.
    $id = $this->postJson('/v1/admin/sst/incidentes', [
        'occurred_at' => '2026-12-31T23:42:00.000Z', 'type' => 'caida', 'description' => 'Se cayó en la moto',
    ])->assertCreated()->json('id');
    $hora = fn () => Carbon::parse(DB::table('safety_incidents')->where('id', $id)->value('occurred_at'))
        ->setTimezone('America/Bogota')->format('Y-m-d H:i');
    expect($hora())->toBe('2026-12-31 18:42');

    $this->putJson("/v1/admin/sst/incidentes/{$id}", ['occurred_at' => '2026-12-30T07:15'])->assertOk();
    expect($hora())->toBe('2026-12-30 07:15');
});

it('la lista de chats resume la preorden con lo que pidió y no con «[Pre-orden]»', function () {
    $json = json_encode(['type' => 'preorder', 'items' => [
        ['name' => 'Arroz blanco 500 g', 'quantity' => 2], ['name' => 'Leche entera 1 L', 'quantity' => 1],
        ['name' => 'Pan tajado integral grande', 'quantity' => 1.5],
    ]]);

    $resumen = ChatsDelPanel::resumenDePreorden($json);
    expect($resumen)->toStartWith('Preorden: Arroz blanco 500 g ×2, Leche entera 1 L')
        ->and(mb_strlen($resumen))->toBeLessThanOrEqual(60)
        ->and($resumen)->toEndWith('…')
        ->and(ChatsDelPanel::resumenDePreorden('{"type":"preorder"}'))->toBe('Preorden');
});

it('un pedido con parte cobrada no sale como pagado hasta cobrarlo completo', function () {
    $e = Pedidos::armar();
    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $pedido, 2)->assertOk();
    $total = (float) DB::table('sales')->where('id', $pedido)->value('total');
    $efectivo = (array) DB::table('payments')->where('sale_id', $pedido)->first();
    // Como el saldo a favor: una parte ya cobrada y el efectivo, por el resto, todavía por cobrar.
    $parte = array_diff_key($efectivo, array_flip(['id', 'created_at', 'updated_at', 'idempotency_key']));
    DB::table('payments')->insert(['amount' => 1000, 'status' => 'succeeded', 'paid_at' => now(), 'idempotency_key' => 'saldo-'.$pedido] + $parte);
    DB::table('payments')->where('id', $efectivo['id'])->update(['status' => 'failed']);
    DB::table('payments')->insert(['amount' => $total - 1000, 'status' => 'pending', 'idempotency_key' => 'resto-'.$pedido] + $parte);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/orders/{$pedido}")->assertOk()->assertJsonPath('paid', 0);

    DB::table('payments')->where('sale_id', $pedido)->where('status', 'pending')->update(['status' => 'succeeded', 'paid_at' => now()]);
    $this->getJson("/v1/admin/orders/{$pedido}")->assertOk()->assertJsonPath('paid', 1);
});

it('escribir en una sección que el área ni siquiera ve dice que no tiene acceso', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'marketing']));

    $this->postJson('/v1/admin/cash-deposits', ['domiciliary_id' => 1, 'amount' => 1000])->assertForbidden()
        ->assertJsonPath('message', 'Tu área (Marketing) no tiene acceso a esta sección.');
    // Donde sí consulta, se le sigue diciendo que solo consulta.
    $this->postJson('/v1/admin/businesses', ['name' => 'Intento'])->assertForbidden()
        ->assertJsonPath('message', 'Tu área (Marketing) puede consultar esta sección, pero no modificarla.');
});

it('los errores de validación dicen el campo en español', function () {
    Sanctum::actingAs(Personas::con(4));

    $mensaje = $this->postJson('/v1/admin/payments/refunds/999999/hecha', ['reference' => 'ab'])
        ->assertStatus(422)->json('errors.reference.0');
    expect($mensaje)->toContain('referencia')->not->toContain('reference');
});
