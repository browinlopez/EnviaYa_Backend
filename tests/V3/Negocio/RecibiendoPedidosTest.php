<?php

declare(strict_types=1);

use App\Events\NegocioCambioDeEstado;
use App\Models\Business;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Filtrar listados no basta: con el id en un favorito se sigue pidiendo. La puerta es el pedido.
function pausarTienda(Business $negocio, ?Carbon $hasta = null): void
{
    DB::table('businesses')->where('id', $negocio->id)
        ->update(['is_accepting_orders' => false, 'accepting_until' => $hasta]);
}

function idsDelEscaparate(): array
{
    Sanctum::actingAs(Personas::con(1));

    return collect(test()->getJson('/v1/businesses/index?light=1&lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)
        ->assertOk()->json('businesses'))->pluck('business_id')->all();
}

it('una tienda nueva recibe pedidos y no tiene hora de cambio', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('business.accepting_orders', true)->assertJsonPath('business.accepting_changed_at', null);
});

it('apagar deja la hora y dice lo que pasa; encender vuelve', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $r = $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => false])->assertOk()
        ->assertJsonPath('business.accepting_orders', false);
    expect($r->json('business.accepting_changed_at'))->not->toBeNull()
        ->and($r->json('message'))->toContain('dejó de recibir');

    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => true])->assertOk()
        ->assertJsonPath('business.accepting_orders', true);
    expect($negocio->fresh()->accepting_orders)->toBeTrue();
});

it('la ficha del negocio no sirve para apagarlo', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/me', ['name' => 'Mercadito V3', 'accepting_orders' => false])->assertOk();

    expect($negocio->fresh()->accepting_orders)->toBeTrue();
});

it('la ficha de la tienda en pausa se sirve, y dice que no recibe', function () {
    $negocio = Tiendas::crear();
    pausarTienda($negocio);
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id])->assertOk();

    expect($r->json('data.accepting_orders') ?? $r->json('accepting_orders'))->toBeFalse();
});

it('no se le puede pedir a una tienda en pausa aunque se tenga su número; encendida, entra', function () {
    $e = Pedidos::armar();
    pausarTienda($e->negocio);

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422);
    expect($r->json('message'))->toContain('por ahora')->and($r->json('message'))->not->toContain('no está disponible')
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);

    DB::table('businesses')->where('id', $e->negocio->id)->update(['is_accepting_orders' => true]);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();
    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1);
});

it('se pausa hasta una hora, y se dice cuál', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $r = $this->putJson('/v1/negocio/me/recibiendo', [
        'accepting_orders' => false, 'accepting_until' => now()->addHours(2)->toIso8601String(),
    ])->assertOk()->assertJsonPath('business.accepting_orders', false);

    expect($r->json('business.accepting_until'))->not->toBeNull()
        ->and($r->json('message'))->toContain('Se enciende sola');
});

it('cuando pasa la hora, la tienda vuelve a recibir sin que nadie la toque', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    pausarTienda($negocio, now()->subMinutes(5));
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('business.accepting_orders', true)->assertJsonPath('business.accepting_until', null);
});

it('una pausa vigente deja la tienda en la lista pero rechaza el pedido; una vencida no', function () {
    $e = Pedidos::armar();
    pausarTienda($e->negocio, now()->addHour());
    expect(idsDelEscaparate())->toContain($e->negocio->id);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422);

    pausarTienda($e->negocio, now()->subMinute());
    expect(idsDelEscaparate())->toContain($e->negocio->id);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();
});

it('encender borra la hora de vuelta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/me/recibiendo', [
        'accepting_orders' => false, 'accepting_until' => now()->addHour()->toIso8601String(),
    ])->assertOk();
    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => true])->assertOk();

    expect($negocio->fresh()->accepting_until)->toBeNull();
});

it('la hora de vuelta no puede ser pasada ni de la semana que viene', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    foreach ([now()->subHour(), now()->addMonth()] as $hasta) {
        $this->putJson('/v1/negocio/me/recibiendo', [
            'accepting_orders' => false, 'accepting_until' => $hasta->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('accepting_until');
    }

    expect($negocio->fresh()->accepting_orders)->toBeTrue();
});

it('la hora de vuelta en UTC queda en el mismo instante, no cinco horas después', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $enUnaHora = now()->addHour();

    $this->putJson('/v1/negocio/me/recibiendo', [
        'accepting_orders' => false, 'accepting_until' => $enUnaHora->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
    ])->assertOk();

    expect(abs($negocio->fresh()->accepting_until->diffInMinutes($enUnaHora)))->toBeLessThan(2);
});

it('no se apaga la tienda de otro', function () {
    [$dueno] = Tiendas::conDueno();
    [, $ajena] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => false], ['X-Negocio' => (string) $ajena->id])
        ->assertForbidden();

    expect($ajena->fresh()->accepting_orders)->toBeTrue();
});

it('apagar avisa en vivo a los otros teléfonos del negocio', function () {
    Event::fake([NegocioCambioDeEstado::class]);
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => false])->assertOk();

    Event::assertDispatched(NegocioCambioDeEstado::class, fn ($e) => $e->negocioId === (int) $negocio->id
        && $e->recibiendo === false
        && $e->broadcastOn()->name === 'private-business.'.$negocio->id
        && $e->broadcastAs() === 'negocio.estado');
});
