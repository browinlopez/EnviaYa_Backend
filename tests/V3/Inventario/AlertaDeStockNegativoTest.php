<?php

declare(strict_types=1);

use App\Services\Inventario\AlertasDeInventario;
use App\Services\Inventario\InventarioV3;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('lo vendido de más aparece «en negativo», no como bajo, y se avisa una vez', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 1);
    $poco = Surtido::oferta($negocio, 2000, 2);
    Sanctum::actingAs($dueno);

    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 4]]])->assertCreated();

    // Con las alertas apagadas el panel igual lo muestra, pero no llega al celular.
    $this->getJson('/v1/negocio/inventario/alertas')->assertOk()
        ->assertJsonPath('negativos.0.products_id', (int) $arroz->product_id)->assertJsonPath('negativos.0.quedan', -3)
        ->assertJsonPath('traslados_por_recibir', 0);
    Artisan::call('inventario:avisar');
    expect(DB::table('notifications')->where('user_id', $dueno->getKey())->where('type', 'inventario_resumen')->count())->toBe(0);

    $this->putJson('/v1/negocio/inventario/ajustes', ['low_stock_alerts' => true])->assertOk();
    $alertas = $this->getJson('/v1/negocio/inventario/alertas')->assertOk();
    expect(collect($alertas->json('bajos'))->pluck('products_id')->all())->toBe([(int) $poco->product_id]);

    Artisan::call('inventario:avisar');
    Artisan::call('inventario:avisar');
    $avisos = DB::table('notifications')->where('user_id', $dueno->getKey())->where('type', 'inventario_resumen')->get();
    expect($avisos)->toHaveCount(1);

    app(InventarioV3::class)->ajustarA($arroz->fresh(), 10, null, fisico: true);
    expect(app(AlertasDeInventario::class)->de((int) $negocio->id)['negativos'])->toBe([]);
});

it('la frase junta stock negativo, lo que se acaba y lo que vence', function () {
    expect(AlertasDeInventario::frase(2, 1, 1))
        ->toBe('1 producto tiene stock negativo, 2 productos se están acabando y 1 está por vencer. Revísalos en Inventario.')
        ->and(AlertasDeInventario::frase(1, 0))->toBe('1 producto se está acabando. Revísalos en Inventario.');
});

it('la tienda destino ve cuántos traslados tiene por recibir', function () {
    [$dueno, $origen] = Tiendas::conDueno();
    $destino = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $destino->getKey());
    $arroz = Surtido::oferta($origen, 3500, 5);
    Sanctum::actingAs($dueno->fresh());

    $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $destino->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 2]]], ['X-Negocio' => (string) $origen->id])->assertCreated();

    $this->getJson('/v1/negocio/inventario/alertas', ['X-Negocio' => (string) $destino->id])->assertOk()
        ->assertJsonPath('traslados_por_recibir', 1);
    $this->getJson('/v1/negocio/inventario/alertas', ['X-Negocio' => (string) $origen->id])->assertOk()
        ->assertJsonPath('traslados_por_recibir', 0);
});
