<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Bold, OSRM y R2 nunca se llaman de verdad: la ruta y la foto se simulan.
function rutaSimulada(): void
{
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc_polilinea']]])]);
}

function fotosSimuladas(): void
{
    config(['filesystems.disks.r2.key' => 'clave-de-prueba']);
    Storage::fake('r2');
    Storage::disk('r2')->buildTemporaryUrlsUsing(fn (string $ruta) => 'https://r2.test/'.$ruta);
}

it('el domiciliario toma, recoge, llega y entrega con PIN y foto: cada paso deja su evento y su prueba', function () {
    rutaSimulada();
    fotosSimuladas();
    $e = Pedidos::armar();
    $id = Flota::aceptado($e, 2);

    // Lo toma él mismo de su lista: queda asignado, aceptado y recogido.
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk()->assertJsonPath('order.state', 3);
    expect(Flota::eventos($id))->toBe(['assigned', 'accepted', 'picked_up'])
        ->and(DB::table('delivery_assignments')->where('sale_id', $id)->value('assigned_by'))->toBe($e->domi->getKey())
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('route_polyline'))->toBe('abc_polilinea');

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    $this->postJson("/v1/domiciliaries/orders/{$id}/evidencia", ['foto' => UploadedFile::fake()->image('puerta.jpg')])
        ->assertCreated();
    Flota::entregar($e, $id, $e->domi);

    expect(Flota::eventos($id))->toBe(['assigned', 'accepted', 'picked_up', 'arrived', 'delivered'])
        ->and(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'completed', 'fulfillment' => 'fulfilled']);

    $pruebas = DB::table('delivery_proofs as p')->join('delivery_events as ev', 'ev.id', '=', 'p.delivery_event_id')
        ->join('delivery_assignments as a', 'a.id', '=', 'ev.delivery_assignment_id')
        ->where('a.sale_id', $id)->orderBy('p.id')->get(['p.proof_type', 'p.media_file_id', 'ev.event_type']);
    expect($pruebas->pluck('proof_type')->all())->toBe(['pin_verified', 'photo'])
        ->and($pruebas->pluck('event_type')->unique()->all())->toBe(['delivered'])
        ->and($pruebas[1]->media_file_id)->not->toBeNull();

    // La ruta trazada se conserva en la entrega del pedido ya entregado (ADR-007 §2).
    $this->getJson("/v1/rutas?order_id={$id}")->assertOk()->assertJsonPath('polilinea', 'abc_polilinea');
});

it('la tienda despacha: el domiciliario lo recibe en la mano sin aceptarlo, y solo él marca la entrega', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    expect(Flota::eventos($id))->toBe(['assigned', 'picked_up'])
        ->and(DB::table('delivery_assignments')->where('sale_id', $id)->value('assigned_by'))->toBe($e->dueno->getKey());

    $e->mover($e->dueno, $id, 4)->assertForbidden();
    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('delivery_proofs')->orderByDesc('id')->value('proof_type'))->toBe('pin_verified');
});

it('una entrega fallida queda en 6 con su evento y su novedad; la tienda la recibe y se cancela', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e, unidades: 2);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'direccion_incorrecta', 'latitude' => 4.61, 'longitude' => -74.08])
        ->assertCreated()->assertJsonPath('data.state', OrdersSales::DEVOLVIENDO);

    $novedad = DB::table('delivery_issues')->where('sale_id', $id)->first();
    expect(Flota::eventos($id))->toBe(['assigned', 'picked_up', 'failed'])
        ->and($novedad->courier_id)->toBe(Flota::domiId($e->domi))
        ->and((float) $novedad->recognized_delivery_fee)->toBe((float) DB::table('sales')->where('id', $id)->value('courier_fee'));

    // El domiciliario lo sigue viendo mientras lo trae de vuelta.
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()->assertJsonPath('resumen.devolviendo', 1);

    Flota::como($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertOk();
    expect(OrdersSales::find($id)->state)->toBe(OrdersSales::CANCELADO)
        ->and(DB::table('delivery_issues')->where('sale_id', $id)->value('received_by'))->toBe($e->dueno->getKey());
});

it('el PIN equivocado no entrega y la entrega sigue en camino', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $malo = str_pad((string) (((int) PinDeEntrega::de($id) + 1) % 1000), 3, '0', STR_PAD_LEFT);

    $e->mover($e->domi, $id, 4, ['pin' => $malo])->assertStatus(422);
    expect(Flota::eventos($id))->not->toContain('delivered')
        ->and(Pedidos::enLaV3($id)->fulfillment)->toBe('dispatched');
});
