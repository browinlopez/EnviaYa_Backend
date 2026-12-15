<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use App\Services\RecordatorioDeProgramados;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Tiempo\Fechas;
use Tests\V3\Ventas\Pedidos;

// Para recoger: «ya está listo» avisa al cliente; programados: se recuerdan antes de la hora.
beforeEach(fn () => Queue::fake());

afterEach(fn () => Carbon::setTestNow());

function avisosDeTipo(int $usuario, string $tipo): int
{
    return DB::table('notifications')->where('user_id', $usuario)->where('type', $tipo)->count();
}

function paraRecoger(Pedidos $e, bool $aceptado = true): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    if ($aceptado) {
        $e->mover($e->dueno, $id, 2)->assertOk();
    }

    return $id;
}

function programadoParaLas10(Pedidos $e): int
{
    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 08:00:00', config('app.timezone')));
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'is_scheduled' => true, 'delivery_date' => Fechas::manana().' 10:00:00',
    ])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();

    return $id;
}

it('«ya está listo» le avisa al cliente que pase a recogerlo, una sola vez', function () {
    $e = Pedidos::armar();
    $id = paraRecoger($e);
    Sanctum::actingAs($e->dueno);

    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertOk();
    expect(DB::table('sale_fulfillments')->where('sale_id', $id)->value('ready_at'))->not->toBeNull()
        ->and(avisosDeTipo($e->vecino->getKey(), 'pedido_listo_para_recoger'))->toBe(1);

    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertOk();
    expect(avisosDeTipo($e->vecino->getKey(), 'pedido_listo_para_recoger'))->toBe(1);
});

it('un pedido a domicilio no se marca «listo para recoger»', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertStatus(422);
});

it('sin aceptar no está listo, y otra tienda no lo marca', function () {
    $e = Pedidos::armar();
    $id = paraRecoger($e, aceptado: false);

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertStatus(422);

    Sanctum::actingAs(Pedidos::armar()->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertForbidden();
    expect(avisosDeTipo($e->vecino->getKey(), 'pedido_listo_para_recoger'))->toBe(0);
});

it('la tienda entrega en la mano un pedido para recoger', function () {
    $e = Pedidos::armar();
    $id = paraRecoger($e);

    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);

    expect(Pedidos::enLaV3($id)->status)->toBe('completed')
        ->and(avisosDeTipo($e->vecino->getKey(), 'pedido_entregado'))->toBe(1);
});

it('aceptar un pedido para recoger no llama a los domiciliarios; uno a domicilio sí', function () {
    $e = Pedidos::armar();
    paraRecoger($e);
    expect(avisosDeTipo($e->domi->getKey(), 'pedido_para_tomar'))->toBe(0);

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    expect(avisosDeTipo($e->domi->getKey(), 'pedido_para_tomar'))->toBe(1);
});

it('media hora antes le recuerda el programado a la tienda y al cliente, una vez, y llama a los domiciliarios', function () {
    $e = Pedidos::armar();
    programadoParaLas10($e);
    expect(avisosDeTipo($e->domi->getKey(), 'pedido_para_tomar'))->toBe(0);

    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 09:35:00', config('app.timezone')));
    expect(RecordatorioDeProgramados::recordar())->toBe(1)
        ->and(avisosDeTipo($e->dueno->getKey(), 'pedido_programado_pronto'))->toBe(1)
        ->and(avisosDeTipo($e->vecino->getKey(), 'recordatorio_programado'))->toBe(1)
        ->and(avisosDeTipo($e->domi->getKey(), 'pedido_para_tomar'))->toBe(1)
        ->and(RecordatorioDeProgramados::recordar())->toBe(0);

    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 09:46:00', config('app.timezone')));
    expect(RecordatorioDeProgramados::recordar())->toBe(1)
        ->and(avisosDeTipo($e->dueno->getKey(), 'pedido_programado_15'))->toBe(1)
        ->and(RecordatorioDeProgramados::recordar())->toBe(0);
});

it('no recuerda los que todavía faltan horas', function () {
    programadoParaLas10(Pedidos::armar());

    expect(RecordatorioDeProgramados::recordar())->toBe(0);
});

it('también recuerda el programado para recoger, a la tienda y al cliente con su código, sin domiciliarios', function () {
    $e = Pedidos::armar();
    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 08:00:00', config('app.timezone')));
    // Así lo manda la app: la hora va en `pickup_time` y en `delivery_date`.
    $pedido = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'pickup' => true, 'address_id' => null, 'is_scheduled' => true,
        'delivery_date' => Fechas::manana().' 10:00:00', 'pickup_time' => Fechas::manana().' 10:00:00',
    ])->assertCreated()->assertJsonPath('order.is_scheduled', true)->json('order');
    $id = (int) $pedido['order_id'];
    $e->mover($e->dueno, $id, 2)->assertOk();

    // La app muestra «Programado para…» con `delivery_date`: llega igual que la hora de recoger.
    $hora = Carbon::parse(Fechas::manana().' 10:00:00', config('app.timezone'));
    expect(Carbon::parse($pedido['delivery_date'])->equalTo($hora))->toBeTrue()
        ->and(Carbon::parse(DB::table('sale_fulfillments')->where('sale_id', $id)->value('scheduled_at'))->equalTo($hora))->toBeTrue();

    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 09:35:00', config('app.timezone')));
    expect(RecordatorioDeProgramados::recordar())->toBe(1)
        ->and(avisosDeTipo($e->dueno->getKey(), 'pedido_programado_pronto'))->toBe(1)
        ->and(avisosDeTipo($e->vecino->getKey(), 'recordatorio_programado'))->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'recordatorio_programado')
            ->value('message'))->toContain('listo para recoger')->toContain((string) PinDeEntrega::de($id))
        ->and(avisosDeTipo($e->domi->getKey(), 'pedido_para_tomar'))->toBe(0)
        ->and(RecordatorioDeProgramados::recordar())->toBe(0);

    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 09:46:00', config('app.timezone')));
    expect(RecordatorioDeProgramados::recordar())->toBe(1)
        ->and(avisosDeTipo($e->dueno->getKey(), 'pedido_programado_15'))->toBe(1);
});

it('el pedido para recoger sin hora no es programado ni se recuerda', function () {
    $e = Pedidos::armar();
    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 08:00:00', config('app.timezone')));
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->assertJsonPath('order.is_scheduled', false)->assertJsonPath('order.delivery_date', null);

    Carbon::setTestNow(Carbon::parse(Fechas::manana().' 08:10:00', config('app.timezone')));
    expect(RecordatorioDeProgramados::recordar())->toBe(0);
});
