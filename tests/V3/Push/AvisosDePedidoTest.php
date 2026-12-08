<?php

declare(strict_types=1);

use App\Jobs\EnviarAvisoPush;
use App\Models\Order\OrdersSales;
use App\Services\AvisoDePedidoNuevo;
use App\Services\Negocios\DuenosDelNegocio;
use App\Services\Push\ResultadoPush;
use App\Services\Push\TransportePush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El websocket solo llega con la app abierta: cada paso del pedido tiene que encolar su push.
beforeEach(fn () => Queue::fake());

function pushPara(int $usuario, string $tipo): ?EnviarAvisoPush
{
    return Queue::pushed(EnviarAvisoPush::class)
        ->first(fn ($job) => (int) $job->userId === $usuario && ($job->datos['tipo'] ?? null) === $tipo);
}

function pedidoNuevoDeAvisos(Pedidos $e): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
}

it('cuando la tienda acepta, al comprador le suena el teléfono', function () {
    $e = Pedidos::armar();
    $id = pedidoNuevoDeAvisos($e);

    $e->mover($e->dueno, $id, 2)->assertOk();

    expect(pushPara($e->vecino->getKey(), 'pedido_aceptado'))->not->toBeNull();
});

it('cuando sale el domiciliario se avisa a los dos, y a cada uno lo suyo', function () {
    $e = Pedidos::armar();
    Flota::despachado($e);

    expect(pushPara($e->domi->getKey(), 'entrega_asignada'))->not->toBeNull()
        ->and(pushPara($e->vecino->getKey(), 'pedido_en_camino'))->not->toBeNull()
        ->and(pushPara($e->vecino->getKey(), 'entrega_asignada'))->toBeNull();
});

it('al entregar se avisa al comprador', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Flota::entregar($e, $id, $e->domi);

    expect(pushPara($e->vecino->getKey(), 'pedido_entregado'))->not->toBeNull();
});

it('el aviso lleva el pedido como texto, para que tocarlo abra ese pedido y no la lista', function () {
    $e = Pedidos::armar();
    $id = pedidoNuevoDeAvisos($e);

    $e->mover($e->dueno, $id, 2)->assertOk();

    // Firebase y APNs rechazan datos que no sean cadenas.
    $job = pushPara($e->vecino->getKey(), 'pedido_aceptado');
    expect($job->datos['order_id'])->toBe((string) $id)
        ->and($job->datos['business_id'])->toBe((string) $e->negocio->id)
        ->and($job->datos['rol'])->toBeString();
});

it('el título dice lo que pasa, no la marca', function () {
    $e = Pedidos::armar();
    $id = pedidoNuevoDeAvisos($e);

    $e->mover($e->dueno, $id, 2)->assertOk();

    $job = pushPara($e->vecino->getKey(), 'pedido_aceptado');
    expect($job->titulo)->toBe('Pedido aceptado')
        ->and($job->cuerpo)->toContain($e->negocio->name);
});

it('una promoción no se envía dos veces: va en bloque con el nombre de la tienda y no por aviso', function () {
    $e = Pedidos::armar();
    DB::table('business_customers')->insert(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    DB::table('device_tokens')->insert(['user_id' => $e->vecino->getKey(), 'token' => 'tok-promo', 'platform' => 'android']);
    $espia = new class implements TransportePush
    {
        public array $envios = [];

        public function enviar(array $tokens, string $titulo, string $cuerpo, array $datos = []): array
        {
            $this->envios[] = compact('tokens', 'titulo');

            return array_fill_keys($tokens, ResultadoPush::entregado());
        }

        public function configurado(): bool
        {
            return true;
        }

        public function nombre(): string
        {
            return 'espía';
        }
    };
    app()->instance(TransportePush::class, $espia);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated();

    expect(pushPara($e->vecino->getKey(), 'promocion'))->toBeNull()
        ->and($espia->envios)->toHaveCount(1)
        ->and($espia->envios[0]['tokens'])->toBe(['tok-promo'])
        ->and($espia->envios[0]['titulo'])->toBe($e->negocio->name);
});

it('un pedido nuevo le suena al dueño de la tienda, con el número y el importe', function () {
    $e = Pedidos::armar();
    $id = pedidoNuevoDeAvisos($e);

    $job = pushPara($e->dueno->getKey(), 'pedido_nuevo');
    expect($job)->not->toBeNull()
        ->and($job->cuerpo)->toContain('#'.$id)->and($job->cuerpo)->toContain('$');
});

it('a cada dueño de la tienda, no solo al primero', function () {
    $e = Pedidos::armar();
    $socia = Tiendas::cuenta('Socia Prueba');
    app(DuenosDelNegocio::class)->vincular((int) $socia->getKey(), (int) $e->negocio->id);

    pedidoNuevoDeAvisos($e);

    expect(pushPara($e->dueno->getKey(), 'pedido_nuevo'))->not->toBeNull()
        ->and(pushPara($socia->getKey(), 'pedido_nuevo'))->not->toBeNull();
});

it('con tarjeta la tienda se entera cuando Bold confirma, no antes; y una sola vez', function () {
    Bold::falso();
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    expect(pushPara($e->dueno->getKey(), 'pedido_nuevo'))->toBeNull();

    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');
    AvisoDePedidoNuevo::anunciar(OrdersSales::findOrFail($id));

    $nuevos = Queue::pushed(EnviarAvisoPush::class, fn ($j) => ($j->datos['tipo'] ?? null) === 'pedido_nuevo');
    expect($nuevos)->toHaveCount(1)
        ->and((int) $nuevos->first()->userId)->toBe($e->dueno->getKey())
        ->and($nuevos->first()->datos['order_id'])->toBe((string) $id);
});
