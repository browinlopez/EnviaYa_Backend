<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\OrderStatusUpdated;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use Illuminate\Support\Facades\Log;

// Lo que cambia la central lo ven en vivo tienda, domiciliarios y Torre, como desde Aliados.
class AvisosDeLaCentral
{
    public function asignado(OrdersSales $order, Domiciliary $nuevo, ?int $anteriorUserId): void
    {
        $order->refresh();
        $nombre = $nuevo->user?->name ?: 'un domiciliario';
        $tienda = $order->business->name ?? 'la tienda';
        $datos = ['order_id' => $order->id];

        Avisos::para($nuevo->user_id, 'entrega_asignada', "Tienes una entrega nueva: pedido #{$order->id}.", $datos);

        if ($anteriorUserId !== null && $anteriorUserId !== (int) $nuevo->user_id) {
            Avisos::para($anteriorUserId, 'entrega_reasignada', "La central le pasó el pedido #{$order->id} a otro domiciliario. Ya no lo lleves.", $datos);
        }

        if ($comprador = $order->buyer?->user_id) {
            // El PIN cambia en cada asignación: el cliente necesita el nuevo para recibir.
            $pin = $order->pin_entrega ? " Tu PIN de entrega es {$order->pin_entrega}." : '';
            $anteriorUserId === null
                ? Avisos::para($comprador, 'pedido_en_camino', "Tu pedido salió de {$tienda} con {$nombre}.{$pin}", $datos)
                : Avisos::para($comprador, 'pedido_reasignado', "Ahora {$nombre} lleva tu pedido de {$tienda}.{$pin}", $datos);
        }

        $this->aLaTienda($order, $anteriorUserId === null
            ? "La central despachó el pedido #{$order->id} con {$nombre}."
            : "La central le pasó el pedido #{$order->id} a {$nombre}.");
        $this->anunciar($order);
    }

    public function aceptado(OrdersSales $order): void
    {
        $order->refresh();

        if ($comprador = $order->buyer?->user_id) {
            Avisos::para($comprador, 'pedido_aceptado', ($order->business->name ?? 'La tienda').' aceptó tu pedido y lo está preparando.', ['order_id' => $order->id]);
        }

        $this->aLaTienda($order, "La central aceptó el pedido #{$order->id}. Ya puedes prepararlo.");

        // Como al aceptar desde Aliados: los domiciliarios se enteran de que hay uno para tomar.
        if (! $order->pickup && ! RecordatorioDeProgramados::faltaMucho($order)) {
            AvisoDePedidoParaTomar::anunciar($order);
        }

        $this->anunciar($order);
    }

    public function devuelto(OrdersSales $order, ?int $anteriorUserId): void
    {
        $order->refresh();

        if ($anteriorUserId !== null) {
            Avisos::para($anteriorUserId, 'entrega_reasignada', "La central devolvió el pedido #{$order->id} a la tienda. Ya no lo lleves.", ['order_id' => $order->id]);
        }

        $this->aLaTienda($order, "La central devolvió el pedido #{$order->id} a tu tienda. Dáselo a otro domiciliario.");
        AvisoDePedidoParaTomar::anunciar($order, excepto: $anteriorUserId);
        $this->anunciar($order);
    }

    public function entregado(OrdersSales $order, ?int $domiciliarioUserId): void
    {
        $order->refresh();
        $datos = ['order_id' => $order->id];

        if ($comprador = $order->buyer?->user_id) {
            Avisos::para($comprador, 'pedido_entregado', 'Tu pedido de '.($order->business->name ?? 'la tienda').' fue entregado. ¿Nos cuentas qué tal?', $datos);
        }

        if ($domiciliarioUserId !== null) {
            Avisos::para($domiciliarioUserId, 'entrega_cerrada_por_la_central', "La central marcó como entregado el pedido #{$order->id}.", $datos);
        }

        $this->aLaTienda($order, "La central marcó como entregado el pedido #{$order->id}.");
        $this->anunciar($order);
    }

    private function aLaTienda(OrdersSales $order, string $mensaje): void
    {
        $order->loadMissing('business.owners');

        foreach ($order->business->owners ?? [] as $dueno) {
            if ($dueno->user_id) {
                Avisos::para($dueno->user_id, 'pedido_movido_por_la_central', $mensaje, ['order_id' => $order->id]);
            }
        }
    }

    // El mismo evento de Aliados: refresca la app del cliente, la tienda y la Torre de otros.
    private function anunciar(OrdersSales $order): void
    {
        try {
            broadcast(new OrderStatusUpdated($order));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el cambio de la central', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
