<?php

declare(strict_types=1);

use App\Jobs\TrazarLaRutaDelPedido;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Cada llamada a Directions se factura: se traza una vez por tienda y casa y se guarda.
beforeEach(function () {
    Queue::fake();
    config(['services.rutas.proveedor' => 'google', 'services.google.maps_server_key' => 'clave-de-prueba']);
    Cache::flush();
    Sanctum::actingAs(Personas::con(1));
});

function googleTrazaBien(): void
{
    Http::fake(['maps.googleapis.com/*' => Http::response(['routes' => [['overview_polyline' => ['points' => 'abc_def']]]])]);
}

function rutaEntrePuntos(string $origen, string $destino)
{
    return test()->getJson("/v1/rutas?origen={$origen}&destino={$destino}");
}

function rutaDeLaEntrega(int $venta): object
{
    return DB::table('sale_fulfillments')->where('sale_id', $venta)->first(['route_polyline', 'route_traced_at']);
}

it('la primera vez se le pregunta a Google y se devuelve la polilínea', function () {
    googleTrazaBien();

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertOk()->assertExactJson(['polilinea' => 'abc_def']);

    Http::assertSentCount(1);
});

it('la misma tienda al mismo edificio no se vuelve a facturar, aunque cambien los decimales', function () {
    googleTrazaBien();

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertOk();
    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertOk();
    rutaEntrePuntos('10.98780,-74.78890', '10.99500,-74.78000')->assertOk();

    Http::assertSentCount(1);
});

it('dos destinos distintos sí son dos rutas distintas', function () {
    googleTrazaBien();

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertOk();
    rutaEntrePuntos('10.9878,-74.7889', '10.9820,-74.7700')->assertOk();

    Http::assertSentCount(2);
});

it('sin clave configurada se responde 503 y no se llama a nadie', function () {
    config(['services.google.maps_server_key' => '']);
    Http::fake();

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertStatus(503);

    Http::assertNothingSent();
});

it('un fallo de Google no se queda guardado en la caché', function () {
    Http::fake(['maps.googleapis.com/*' => Http::response('se cayó', 500)]);

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertStatus(503);

    expect(Cache::has('ruta:v2:'.md5('10.98780,-74.78890|10.99500,-74.78000')))->toBeFalse();
});

it('las coordenadas mal formadas se rechazan antes de gastar una llamada', function () {
    Http::fake();

    $this->getJson('/v1/rutas?origen=por-ahi&destino=10.99,-74.78')->assertUnprocessable();

    Http::assertNothingSent();
});

it('sin sesión no se traza nada', function () {
    app('auth')->forgetGuards();
    Http::fake();

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertUnauthorized();

    Http::assertNothingSent();
});

it('con el número del pedido se traza una vez y se guarda en la entrega', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Queue::assertPushed(TrazarLaRutaDelPedido::class, fn ($job) => $job->orderId === $id);
    googleTrazaBien();

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/rutas?order_id={$id}")->assertOk()->assertExactJson(['polilinea' => 'abc_def']);
    Cache::flush();
    Sanctum::actingAs($e->vecino);
    $this->getJson("/v1/rutas?order_id={$id}")->assertOk()->assertExactJson(['polilinea' => 'abc_def']);

    expect(rutaDeLaEntrega($id)->route_polyline)->toBe('abc_def')
        ->and(rutaDeLaEntrega($id)->route_traced_at)->not->toBeNull();
    Http::assertSentCount(1);
});

it('un fallo de Google NO deja el pedido marcado como ya trazado', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Http::fake(['maps.googleapis.com/*' => Http::response([], 500)]);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/rutas?order_id={$id}")->assertStatus(503);

    expect(rutaDeLaEntrega($id))->toEqual((object) ['route_polyline' => null, 'route_traced_at' => null]);
});

it('la ruta de un pedido ajeno no se sirve, ni se gasta una llamada', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    googleTrazaBien();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson("/v1/rutas?order_id={$id}")->assertNotFound();
    $this->getJson('/v1/rutas?order_id=999999999')->assertNotFound();

    Http::assertNothingSent();
});

it('el domiciliario que lo lleva sí ve la ruta', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    googleTrazaBien();

    Sanctum::actingAs($e->domi);
    $this->getJson("/v1/rutas?order_id={$id}")->assertOk()->assertJsonPath('polilinea', 'abc_def');
});

it('un pedido sin coordenadas no revienta: se responde sin trazado', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['latitude' => null, 'longitude' => null]);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    Http::fake();

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/rutas?order_id={$id}")->assertStatus(503);

    Http::assertNothingSent();
});

it('con OSRM se traza sin clave, en «lng,lat», y un «no hay ruta» no se repregunta', function () {
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test',
        'services.google.maps_server_key' => '']);
    Http::fake([
        'osrm.test/route/v1/driving/-74.78890,10.98780;*' => Http::response(['routes' => [['geometry' => 'osrm_poly']]]),
        'osrm.test/*' => Http::response(['code' => 'NoRoute', 'routes' => []]),
    ]);

    rutaEntrePuntos('10.9878,-74.7889', '10.9950,-74.7800')->assertOk()->assertJsonPath('polilinea', 'osrm_poly');
    Http::assertSent(fn ($r) => str_contains($r->url(), '-74.78890,10.98780;-74.78000,10.99500'));

    rutaEntrePuntos('11.0000,-74.8000', '11.0100,-74.8100')->assertStatus(503);
    rutaEntrePuntos('11.0000,-74.8000', '11.0100,-74.8100')->assertStatus(503);
    Http::assertSentCount(2);
});
