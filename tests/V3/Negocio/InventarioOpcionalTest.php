<?php

declare(strict_types=1);

use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

function avisosDeInventario(int $usuario): int
{
    return DB::table('notifications')->where('user_id', $usuario)->where('type', 'inventario_resumen')->count();
}

it('con todo apagado la tienda no recibe avisos ni puede usar compras, pero sí contar', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Surtido::oferta($negocio, 2000, 1);
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/inventario/ajustes')->assertOk()
        ->assertJsonPath('ajustes.low_stock_alerts', false)->assertJsonPath('ajustes.purchases', false)
        ->assertJsonPath('waitlist_disponible', false);
    $this->getJson('/v1/negocio/inventario/alertas')->assertOk()->assertJsonPath('bajos', [])->assertJsonPath('por_vencer', []);
    $this->getJson('/v1/negocio/inventario/proveedores')->assertForbidden();
    $this->postJson('/v1/negocio/inventario/conteos')->assertCreated();

    Artisan::call('inventario:avisar');
    expect(avisosDeInventario((int) $dueno->getKey()))->toBe(0);
});

it('la lista de espera no se puede encender hasta la app de enero', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/inventario/ajustes', ['waitlist' => true])->assertUnprocessable();
    $this->putJson('/v1/negocio/inventario/ajustes', ['low_stock_alerts' => true, 'default_min_stock' => 3])->assertOk()
        ->assertJsonPath('ajustes.low_stock_alerts', true)->assertJsonPath('ajustes.default_min_stock', 3)
        ->assertJsonPath('ajustes.waitlist', false);
});

it('avisa una vez lo que se acaba, con mínimo propio o general, y vuelve a avisar tras reponer', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $poco = Surtido::oferta($negocio, 2000, 2);
    $propio = Surtido::oferta($negocio, 2000, 8);
    Surtido::oferta($negocio, 2000, 50);
    $libra = Surtido::oferta($negocio, 9000, 1, ['sale_unit' => 'libra']);
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/inventario/ajustes', ['low_stock_alerts' => true])->assertOk();
    $this->putJson("/v1/negocio/productos/{$propio->product_id}/minimo", ['min_stock' => 10])->assertOk();

    $bajos = collect($this->getJson('/v1/negocio/inventario/alertas')->assertOk()->json('bajos'))->pluck('products_id')->all();
    // La libra sin mínimo propio no avisa: «5» no dice nada en peso.
    expect($bajos)->toEqualCanonicalizing([(int) $poco->product_id, (int) $propio->product_id])
        ->and($bajos)->not->toContain((int) $libra->product_id);

    Artisan::call('inventario:avisar');
    Artisan::call('inventario:avisar');
    expect(avisosDeInventario((int) $dueno->getKey()))->toBe(1);

    app(InventarioV3::class)->ajustarA($poco, 30, null);
    Artisan::call('inventario:avisar');
    expect(avisosDeInventario((int) $dueno->getKey()))->toBe(1);

    app(InventarioV3::class)->ajustarA($poco, 1, null);
    Artisan::call('inventario:avisar');
    expect(avisosDeInventario((int) $dueno->getKey()))->toBe(2);
});

it('avisa lo que vence dentro de los días elegidos', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $pronto = Surtido::oferta($negocio, 2000, 4);
    $lejos = Surtido::oferta($negocio, 2000, 4);
    $inventario = app(InventarioV3::class);
    $inventario->fijarVencimiento($pronto, now()->addDays(5)->toDateString(), null);
    $inventario->fijarVencimiento($lejos, now()->addDays(60)->toDateString(), null);
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/inventario/ajustes', ['expiry_alerts' => true, 'expiry_days' => 10])->assertOk();

    $vencen = collect($this->getJson('/v1/negocio/inventario/alertas')->json('por_vencer'))->pluck('products_id')->all();
    expect($vencen)->toBe([(int) $pronto->product_id]);
});

it('proveedores y compras: ninguna tienda ve las de otra y recibir dos veces suma una', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [$otro] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 3000, 2);
    Sanctum::actingAs($dueno);
    $this->putJson('/v1/negocio/inventario/ajustes', ['purchases' => true])->assertOk();

    $proveedor = $this->postJson('/v1/negocio/inventario/proveedores', ['name' => 'Distribuidora La 14', 'phone' => '3001234567'])
        ->assertCreated()->json('id');
    $compra = $this->postJson('/v1/negocio/inventario/compras', [
        'supplier_id' => $proveedor,
        'lineas' => [['products_id' => $oferta->product_id, 'cantidad' => 10, 'precio' => 1800]],
    ])->assertCreated()->assertJsonPath('compra.status', 'pedido')->assertJsonPath('compra.total', 18000);
    $linea = $compra->json('compra.lineas.0.id');

    $parcial = ['referencia' => 'entrega-1', 'lineas' => [['id' => $linea, 'cantidad' => 4]]];
    $this->postJson("/v1/negocio/inventario/compras/{$compra->json('compra.id')}/recibir", $parcial)->assertOk()
        ->assertJsonPath('estado', 'parcial');
    $this->postJson("/v1/negocio/inventario/compras/{$compra->json('compra.id')}/recibir", $parcial)->assertOk()
        ->assertJsonPath('repetida', true);
    $this->postJson("/v1/negocio/inventario/compras/{$compra->json('compra.id')}/recibir", [
        'referencia' => 'entrega-2', 'lineas' => [['id' => $linea, 'cantidad' => 6]], 'actualizar_costo' => [$oferta->product_id],
    ])->assertOk()->assertJsonPath('estado', 'recibido');

    // El trigger diferido exige el renglón de recepción de cada movimiento de compra.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(12.0)
        ->and((float) DB::table('business_products')->where('id', $oferta->id)->value('unit_cost'))->toBe(1800.0);

    $this->postJson("/v1/negocio/inventario/compras/{$compra->json('compra.id')}/recibir", [
        'referencia' => 'entrega-3', 'lineas' => [['id' => $linea, 'cantidad' => 1]],
    ])->assertConflict();

    Sanctum::actingAs($otro);
    $this->putJson('/v1/negocio/inventario/ajustes', ['purchases' => true])->assertOk();
    $this->getJson('/v1/negocio/inventario/proveedores')->assertOk()->assertJsonCount(0, 'proveedores');
    $this->getJson("/v1/negocio/inventario/compras/{$compra->json('compra.id')}")->assertNotFound();
    $this->postJson('/v1/negocio/inventario/compras', [
        'supplier_id' => $proveedor, 'lineas' => [['products_id' => $oferta->product_id, 'cantidad' => 1, 'precio' => 1]],
    ])->assertNotFound();
});

it('dos tiendas pueden tener un proveedor sin correo o con el mismo correo', function () {
    [$a] = Tiendas::conDueno();
    [$b] = Tiendas::conDueno();
    foreach ([$a, $b] as $dueno) {
        Sanctum::actingAs($dueno);
        $this->putJson('/v1/negocio/inventario/ajustes', ['purchases' => true])->assertOk();
        $this->postJson('/v1/negocio/inventario/proveedores', ['name' => 'Huevos Don Pedro'])->assertCreated();
        $this->postJson('/v1/negocio/inventario/proveedores', ['name' => 'Lácteos', 'email' => 'ventas@lacteos.co'])->assertCreated();
    }
});

it('el conteo deja el saldo en lo contado, sirve de primera carga y aprobar dos veces ajusta una', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $con = Surtido::oferta($negocio, 2000, 10);
    $sin = Surtido::oferta($negocio, 2000, 0);
    Sanctum::actingAs($dueno);

    $id = $this->postJson('/v1/negocio/inventario/conteos')->assertCreated()->json('conteo.id');
    expect($this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id'))->toBe($id);

    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $con->product_id, 'contado' => 7])->assertOk();
    $renglones = collect($this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $sin->product_id, 'contado' => 15])
        ->assertOk()->json('conteo.renglones'))->keyBy('products_id');
    expect($renglones[(int) $con->product_id]['diferencia'])->toEqual(-3)
        ->and($renglones[(int) $sin->product_id]['diferencia'])->toEqual(15);

    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertOk()->assertJsonPath('ajustados', 2);
    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertOk()->assertJsonPath('ajustados', 0);

    expect((float) Surtido::saldo($con)->on_hand)->toBe(7.0)
        ->and((float) Surtido::saldo($sin->fresh())->on_hand)->toBe(15.0)
        ->and(count(Surtido::movimientos($con)))->toBe(2);
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $con->product_id, 'contado' => 1])->assertConflict();
});

it('un conteo de otra tienda no se ve ni se aprueba', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [$otro] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 2000, 3);
    Sanctum::actingAs($dueno);
    $id = $this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $oferta->product_id, 'contado' => 1])->assertOk();

    Sanctum::actingAs($otro);
    $this->getJson("/v1/negocio/inventario/conteos/{$id}")->assertNotFound();
    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertNotFound();
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(3.0);
});
