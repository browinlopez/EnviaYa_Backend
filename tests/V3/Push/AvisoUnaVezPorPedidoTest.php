<?php

declare(strict_types=1);

use App\Jobs\EnviarAvisoPush;
use App\Services\Avisos;
use App\Services\Push\EntregaDelPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Lo que en la vida de un pedido pasa una vez se avisa una vez: cinco «entregado» eran ruido.
beforeEach(fn () => Queue::fake());

function avisosDeUnaVez(int $usuario): int
{
    return DB::table('notifications')->where('user_id', $usuario)->count();
}

it('el mismo aviso de entrega para el mismo pedido no se repite, ni en la campana ni en el teléfono', function () {
    $u = (int) Personas::con(1)->getKey();

    Avisos::para($u, 'pedido_entregado', 'Entregado', ['order_id' => 204]);
    Avisos::para($u, 'pedido_entregado', 'Entregado', ['order_id' => 204]);
    Avisos::para($u, 'pedido_entregado', 'Entregado', ['order_id' => 205]);

    expect(avisosDeUnaVez($u))->toBe(2)
        ->and(Queue::pushed(EnviarAvisoPush::class))->toHaveCount(2);
});

it('lo que sí puede repetirse se sigue avisando', function () {
    $u = (int) Personas::con(1)->getKey();

    Avisos::para($u, 'pedido_soltado', 'Lo soltaron', ['order_id' => 204]);
    Avisos::para($u, 'pedido_soltado', 'Lo soltaron', ['order_id' => 204]);
    Avisos::para($u, 'mensaje_nuevo', 'Hola', ['chat_id' => 7]);
    Avisos::para($u, 'mensaje_nuevo', 'Hola', ['chat_id' => 7]);

    // Los dos mensajes del mismo chat son un aviso, pero cada uno suena.
    expect(avisosDeUnaVez($u))->toBe(3)
        ->and(Queue::pushed(EnviarAvisoPush::class))->toHaveCount(4);
});

it('un pedido real deja un aviso por paso al comprador, aunque la entrega se avise otra vez', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    Avisos::para($e->vecino->getKey(), 'pedido_entregado', 'Otra vez', ['order_id' => $id]);

    expect(DB::table('notifications')->where('user_id', $e->vecino->getKey())->orderBy('id')->pluck('type')->all())
        ->toBe(['pedido_aceptado', 'pedido_en_camino', 'pedido_entregado']);
});

it('el push de un pedido lleva la etiqueta con la que la app lo quita de la barra', function () {
    $u = (int) Personas::con(1)->getKey();
    Avisos::para($u, 'pedido_aceptado', 'Lo aceptaron', ['order_id' => 204]);
    Avisos::para($u, 'mensaje_nuevo', 'Hola', ['chat_id' => 7]);

    $etiquetas = Queue::pushed(EnviarAvisoPush::class)
        ->map(fn ($job) => (new ReflectionProperty($job, 'datos'))->getValue($job)[EntregaDelPush::ETIQUETA] ?? null);
    expect($etiquetas->all())->toBe(['pedido-204', 'chat-7']);
});
