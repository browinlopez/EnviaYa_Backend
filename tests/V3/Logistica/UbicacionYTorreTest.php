<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('el domiciliario reporta su posición y la ubicación actual sale de la última, solo para quien puede verla', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e);

    Flota::como($e->domi);
    foreach ([[4.6100000, -74.0800000], [4.6120000, -74.0790000]] as [$lat, $lng]) {
        $this->postJson('/v1/orders/geolocation', [
            'domiciliary_id' => $domi, 'orderSales_id' => $id, 'latitude' => $lat, 'longitude' => $lng,
        ])->assertCreated()->assertJsonPath('data.domiciliary_id', $domi)->assertJsonPath('data.orderSales_id', $id);
    }

    expect(DB::table('courier_location_history')->where('courier_id', $domi)->count())->toBe(2)
        ->and((float) DB::table('v_courier_current_locations')->where('courier_id', $domi)->value('latitude'))->toBe(4.612);

    // La tienda a la que reparte y el comprador con su pedido en camino la ven; un extraño no.
    foreach ([$e->dueno, $e->vecino, $e->domi] as $quien) {
        Flota::como($quien);
        $this->getJson("/v1/orders/geolocation/latest?domiciliary_id={$domi}")->assertOk()
            ->assertJsonPath('latitude', '4.612000')->assertJsonPath('orderSales_id', $id);
    }
    Flota::como(Personas::con(1));
    $this->getJson("/v1/orders/geolocation/latest?domiciliary_id={$domi}")->assertForbidden();
});

it('la torre de control muestra la flota de la tienda con lo que lleva, su efectivo y su posición con edad', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $libre = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e, unidades: 2);
    DB::table('courier_location_history')->insert([
        ['courier_id' => $domi, 'sale_id' => $id, 'latitude' => 4.61, 'longitude' => -74.08, 'created_at' => now()->subMinutes(5)],
        ['courier_id' => Flota::domiId($libre), 'sale_id' => null, 'latitude' => 4.62, 'longitude' => -74.09, 'created_at' => now()->subDay()],
    ]);

    Flota::como($e->dueno);
    $flota = collect($this->getJson('/v1/negocio/torre')->assertOk()
        ->assertJsonPath('busines_id', $e->negocio->id)->json('flota'))->keyBy('domiciliary_id');

    expect($flota)->toHaveCount(2)
        ->and($flota[$domi]['a_bordo'])->toBe(1)
        ->and($flota[$domi]['pedidos'][0]['orderSales_id'])->toBe($id)
        ->and($flota[$domi]['pedidos'][0]['en_efectivo'])->toBeTrue()
        ->and($flota[$domi]['posicion']['hace_minutos'])->toBe(5)
        ->and($flota[$domi]['posicion']['orderSales_id'])->toBe($id)
        // Más vieja que la ventana de doce horas cuenta como «sin posición».
        ->and($flota[Flota::domiId($libre)]['posicion'])->toBeNull()
        ->and($flota[Flota::domiId($libre)]['a_bordo'])->toBe(0);

    // La lista para despachar cuenta lo mismo que la torre.
    $lista = collect($this->getJson('/v1/negocio/domiciliarios')->assertOk()->json('domiciliaries'))->keyBy('domiciliary_id');
    expect($lista[$domi]['active_orders'])->toBe(1)->and($lista[$domi]['en_camino_tuyos'])->toBe(1)
        ->and($lista[Flota::domiId($libre)]['active_orders'])->toBe(0);
});

it('ADR-007 §2: la poda diaria borra solo las posiciones de más de 90 días y la ruta del pedido se queda', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e);
    DB::table('sale_fulfillments')->where('sale_id', $id)->update(['route_polyline' => 'ruta_guardada']);
    DB::table('courier_location_history')->insert([
        ['courier_id' => $domi, 'sale_id' => $id, 'latitude' => 4.6, 'longitude' => -74.0, 'created_at' => now()->subDays(91)],
        ['courier_id' => $domi, 'sale_id' => $id, 'latitude' => 4.6, 'longitude' => -74.0, 'created_at' => now()->subDays(89)],
        ['courier_id' => $domi, 'sale_id' => null, 'latitude' => 4.6, 'longitude' => -74.0, 'created_at' => now()],
    ]);

    $this->artisan('ubicaciones:podar', ['--seco' => true])->assertSuccessful();
    expect(DB::table('courier_location_history')->where('courier_id', $domi)->count())->toBe(3);

    $this->artisan('ubicaciones:podar')->assertSuccessful();

    expect(DB::table('courier_location_history')->where('courier_id', $domi)->count())->toBe(2)
        ->and(DB::table('courier_location_history')->where('created_at', '<', now()->subDays(90))->count())->toBe(0)
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('route_polyline'))->toBe('ruta_guardada')
        ->and(DB::table('platform_settings')->where('key', 'operacion.ultima_poda_ubicaciones')->exists())->toBeTrue();
});

it('la poda está programada todos los días', function () {
    $tarea = collect(app(Schedule::class)->events())
        ->first(fn ($t) => str_contains((string) $t->command, 'ubicaciones:podar'));

    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBe('0 4 * * *');
});

it('otra tienda no ve en su torre a los domiciliarios ajenos', function () {
    $e = Pedidos::armar();
    Flota::despachado($e);
    [$otroDueno] = Tiendas::conDueno();

    Flota::como($otroDueno);
    $this->getJson('/v1/negocio/torre')->assertOk()->assertJsonCount(0, 'flota');
});

it('un pedido reasignado ya no cuenta para el domiciliario de antes, igual que en la torre', function () {
    $e = Pedidos::armar();
    $antes = Flota::domiId($e->domi);
    $nuevo = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e, unidades: 1);

    DB::table('delivery_assignments')->where('sale_id', $id)->whereNull('ended_at')
        ->update(['ended_at' => now(), 'end_reason' => 'reassigned']);
    DB::table('delivery_assignments')->insert([
        'sale_id' => $id, 'business_id' => $e->negocio->id,
        'courier_id' => Flota::domiId($nuevo), 'assigned_at' => now(),
    ]);

    Flota::como($e->dueno);
    $lista = collect($this->getJson('/v1/negocio/domiciliarios')->assertOk()->json('domiciliaries'))->keyBy('domiciliary_id');
    $torre = collect($this->getJson('/v1/negocio/torre')->assertOk()->json('flota'))->keyBy('domiciliary_id');

    expect($lista[$antes]['active_orders'])->toBe(0)->and($lista[$antes]['en_camino_tuyos'])->toBe(0)
        ->and($lista[Flota::domiId($nuevo)]['en_camino_tuyos'])->toBe(1)
        ->and($torre[$antes]['a_bordo'])->toBe(0)
        ->and($torre[Flota::domiId($nuevo)]['a_bordo'])->toBe(1);
});
