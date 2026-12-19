<?php

declare(strict_types=1);

use App\Jobs\AvisarTandaDePedidoParaTomar;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Services\AvisoDePedidoParaTomar;
use App\Services\DesempenoDeDomiciliarios;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// El aviso «para tomar» sale por tandas según el nivel con la tienda; quien no es Oro espera poco.
beforeEach(fn () => Queue::fake());

function escAvisos(User $quien): int
{
    return DB::table('notifications')->where('user_id', $quien->getKey())->where('type', 'pedido_para_tomar')->count();
}

/** @param  array<int, array{0: ?float, 1: string, 2?: bool}>  $niveles  courier_id => [score, tier, provisional] */
function escNiveles(array $niveles): void
{
    $filas = collect($niveles)->map(fn (array $n, int $id) => [
        'domiciliary_id' => $id, 'score' => $n[0], 'tier' => $n[1], 'provisional' => $n[2] ?? false,
    ])->values()->all();

    $falso = Mockery::mock(DesempenoDeDomiciliarios::class);
    $falso->shouldReceive('deLaTienda')->andReturn(['domiciliarios' => $filas]);
    app()->instance(DesempenoDeDomiciliarios::class, $falso);
}

/** @param  list<User>  $quienes */
function escTanda(int $segundos, array $quienes): void
{
    $esperados = collect($quienes)->map(fn (User $u) => Flota::domiId($u))->sort()->values()->all();

    Queue::assertPushed(AvisarTandaDePedidoParaTomar::class, fn ($job) => $job->delay === $segundos
        && collect($job->domiciliarios)->sort()->values()->all() === $esperados);
}

it('Oro recibe al instante; Plata y provisionales a los 10 s; Bronce y sin datos a los 20 s', function () {
    $e = Pedidos::armar();
    [$plata, $nuevo, $bronce, $sinDatos] = [Flota::otroDomi($e->negocio), Flota::otroDomi($e->negocio),
        Flota::otroDomi($e->negocio), Flota::otroDomi($e->negocio)];
    escNiveles([
        Flota::domiId($e->domi) => [92.0, 'oro'],
        Flota::domiId($plata) => [75.0, 'plata'],
        Flota::domiId($nuevo) => [100.0, 'provisional', true],
        Flota::domiId($bronce) => [40.0, 'bronce'],
        Flota::domiId($sinDatos) => [null, 'provisional', true],
    ]);

    Flota::aceptado($e);

    expect(escAvisos($e->domi))->toBe(1)
        ->and(escAvisos($plata) + escAvisos($nuevo) + escAvisos($bronce) + escAvisos($sinDatos))->toBe(0);
    Queue::assertPushed(AvisarTandaDePedidoParaTomar::class, 2);
    escTanda(10, [$plata, $nuevo]);
    escTanda(20, [$bronce, $sinDatos]);
});

it('sin nadie en Oro, la Plata sale al instante y el Bronce a los 10 s', function () {
    $e = Pedidos::armar();
    $bronce = Flota::otroDomi($e->negocio);
    escNiveles([Flota::domiId($e->domi) => [80.0, 'plata'], Flota::domiId($bronce) => [50.0, 'bronce']]);

    Flota::aceptado($e);

    expect(escAvisos($e->domi))->toBe(1)->and(escAvisos($bronce))->toBe(0);
    Queue::assertPushed(AvisarTandaDePedidoParaTomar::class, 1);
    escTanda(10, [$bronce]);
});

it('con un solo domiciliario sale al instante y ni se calcula el desempeño', function () {
    $e = Pedidos::armar();
    $this->mock(DesempenoDeDomiciliarios::class)->shouldNotReceive('deLaTienda');

    Flota::aceptado($e);

    expect(escAvisos($e->domi))->toBe(1);
    Queue::assertNotPushed(AvisarTandaDePedidoParaTomar::class);
});

it('si el desempeño falla, se avisa a todos al instante', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $this->mock(DesempenoDeDomiciliarios::class)->shouldReceive('deLaTienda')->andThrow(new RuntimeException('caído'));

    Flota::aceptado($e);

    expect(escAvisos($e->domi))->toBe(1)->and(escAvisos($otro))->toBe(1);
    Queue::assertNotPushed(AvisarTandaDePedidoParaTomar::class);
});

it('quien soltó el pedido no entra en ninguna tanda', function () {
    $e = Pedidos::armar();
    $plata = Flota::otroDomi($e->negocio);
    $bronce = Flota::otroDomi($e->negocio);
    escNiveles([
        Flota::domiId($e->domi) => [95.0, 'oro'],
        Flota::domiId($plata) => [72.0, 'plata'],
        Flota::domiId($bronce) => [30.0, 'bronce'],
    ]);
    $id = Flota::despachado($e);
    DB::table('notifications')->where('type', 'pedido_para_tomar')->delete();
    Queue::fake();

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'moto'])->assertOk();

    expect(escAvisos($e->domi))->toBe(0)->and(escAvisos($plata))->toBe(1)->and(escAvisos($bronce))->toBe(0);
    Queue::assertPushed(AvisarTandaDePedidoParaTomar::class, 1);
    escTanda(10, [$bronce]);
});

it('la tanda en cola avisa si el pedido sigue para tomar y calla si ya lo tomaron', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $tercero = Flota::otroDomi($e->negocio);
    $libre = Flota::aceptado($e);
    $tomado = Flota::despachado($e);
    DB::table('notifications')->where('type', 'pedido_para_tomar')->delete();

    (new AvisarTandaDePedidoParaTomar($libre, [Flota::domiId($otro)]))->handle();
    (new AvisarTandaDePedidoParaTomar($tomado, [Flota::domiId($tercero)]))->handle();

    expect(escAvisos($otro))->toBe(1)->and(escAvisos($tercero))->toBe(0)
        ->and(AvisoDePedidoParaTomar::sigueParaTomar(OrdersSales::findOrFail($tomado)))->toBeFalse();
});

it('la tanda en cola no avisa a quien terminó por hoy mientras esperaba', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::aceptado($e);
    DB::table('notifications')->where('type', 'pedido_para_tomar')->delete();
    DB::table('couriers')->where('user_id', $otro->getKey())->update(['is_available' => false]);

    (new AvisarTandaDePedidoParaTomar($id, [Flota::domiId($otro)]))->handle();

    expect(escAvisos($otro))->toBe(0);
});

it('con el desempeño de verdad, quien es Oro con la tienda va primero', function () {
    $e = Pedidos::armar();
    for ($i = 0; $i < 10; $i++) {
        $id = Flota::despachado($e);
        $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    }
    DB::table('courier_reviews')->insert([
        'courier_id' => Flota::domiId($e->domi), 'sale_id' => $id, 'qualification' => 5, 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $nuevo = Flota::otroDomi($e->negocio);
    DB::table('notifications')->where('type', 'pedido_para_tomar')->delete();
    Queue::fake();

    Flota::aceptado($e);

    expect(escAvisos($e->domi))->toBe(1)->and(escAvisos($nuevo))->toBe(0);
    escTanda(10, [$nuevo]);
});
