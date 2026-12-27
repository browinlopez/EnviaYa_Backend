<?php

declare(strict_types=1);

use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('las cifras dicen cuántos se acabaron, cuántos vencen pronto y cuántos nunca se contaron', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $hay = Surtido::oferta($negocio, 3500, 10);
    $acabado = Surtido::oferta($negocio, 2000, 2);
    $pronto = Surtido::oferta($negocio, 2000, 4);
    $sinContar = Surtido::oferta($negocio, 1500, 0);
    $inventario = app(InventarioV3::class);
    $inventario->ajustarA($acabado, 0, null, fisico: true);
    $inventario->fijarVencimiento($pronto, now()->addDays(5)->toDateString(), null);
    $inventario->fijarVencimiento($hay, now()->addDays(90)->toDateString(), null);
    Sanctum::actingAs($dueno);
    // Con el aviso al celular apagado igual cuenta: la cifra usa los días de aviso de la tienda.
    $this->putJson('/v1/negocio/inventario/ajustes', ['expiry_days' => 10])->assertOk();

    expect(DB::table('inventory_movements')->where('business_product_id', $sinContar->id)->exists())->toBeFalse();

    $this->getJson('/v1/negocio/inventario/existencias')->assertOk()
        ->assertJsonPath('totales.productos', 4)
        ->assertJsonPath('totales.agotados', 1)
        ->assertJsonPath('totales.por_vencer', 1)
        ->assertJsonPath('totales.sin_contar', 1);

    // Tocar la cifra filtra la lista con el mismo criterio.
    foreach (['agotados' => $acabado, 'por_vencer' => $pronto, 'sin_contar' => $sinContar] as $filtro => $oferta) {
        $this->getJson("/v1/negocio/inventario/existencias?filtro={$filtro}")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('existencias.0.products_id', (int) $oferta->product_id);
    }
    $this->getJson('/v1/negocio/inventario/existencias?filtro=otro')->assertStatus(422)->assertJsonValidationErrors('filtro');
});

it('cada fila trae la foto del producto, o null si no tiene', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $conFoto = Surtido::oferta($negocio, 3500, 1, producto: Surtido::producto(['name' => 'Con foto', 'image' => 'https://img.test/a.jpg']));
    $sinFoto = Surtido::oferta($negocio, 3500, 1, producto: Surtido::producto(['name' => 'Sin foto', 'image' => null]));
    Sanctum::actingAs($dueno);

    $filas = collect($this->getJson('/v1/negocio/inventario/existencias')->assertOk()->json('existencias'))->keyBy('products_id');
    expect($filas[(int) $conFoto->product_id]['image'])->toBe('https://img.test/a.jpg')
        ->and($filas[(int) $sinFoto->product_id]['image'])->toBeNull();
});
