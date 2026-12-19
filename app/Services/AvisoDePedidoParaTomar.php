<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\AvisarTandaDePedidoParaTomar;
use App\Models\Domiciliary;
use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\OrdersSales;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * «HAY UN PEDIDO PARA TOMAR», A LOS DOMICILIARIOS DEL NEGOCIO.
 *
 * Cuando el negocio acepta un pedido (1 → 2) ese pedido aparece en «Para
 * tomar» de sus domiciliarios… si alguno abre la app y mira. El aviso de
 * pedido nuevo (`pedido_nuevo`) sólo les llega a los dueños, y en el estado 1,
 * cuando todavía no hay nada que llevar. Quien reparte se enteraba tarde o no
 * se enteraba.
 *
 * Ahora les llega a TODOS los domiciliarios vinculados y disponibles: un push
 * si tienen la app cerrada y, con la app abierta, el aviso de arriba con su
 * botón «Tomar». No es una oferta con cuenta atrás --eso se descartó: en
 * VeciPa'Ya cada negocio tiene su gente y la elige--: es un aviso. El primero
 * que toca «Tomar» se lo queda; el servidor ya bloquea la fila al despachar
 * (`OrderController::updateStatus`), así que dos a la vez no lo pueden tomar.
 *
 * A quien no está disponible --«Terminar por hoy»-- no se le avisa: es lo que
 * pidió al apagar.
 */
class AvisoDePedidoParaTomar
{
    // Segundos de cada tanda (Oro; Plata y nuevos; Bronce y sin datos): cortos para no castigar de más.
    public const ESPERAS = [0, 10, 20];

    /**
     * @param  int|null  $excepto  El user_id que NO recibe el aviso: quien
     *                             acaba de soltar el pedido no tiene por qué
     *                             ver que «hay uno para tomar» --es el suyo--.
     */
    public static function anunciar(OrdersSales $order, ?int $excepto = null): void
    {
        try {
            $order->loadMissing('business.domiciliaries');

            $negocio = $order->business;
            if (! $negocio) {
                return;
            }

            $elegibles = $negocio->domiciliaries
                ->filter(fn (Domiciliary $d) => self::disponible($d) && (int) $d->user_id !== $excepto)
                ->map(fn (Domiciliary $d) => (int) $d->getKey())->values();

            foreach (self::tandas((int) $negocio->busines_id, $elegibles) as $i => $ids) {
                if ($i === 0) {
                    self::avisar($order, $ids);

                    continue;
                }

                try {
                    AvisarTandaDePedidoParaTomar::dispatch((int) $order->orderSales_id, $ids)->delay(self::ESPERAS[$i]);
                } catch (\Throwable $e) {
                    // Sin cola no hay espera posible: mejor avisar ya que dejar a alguien sin enterarse.
                    self::avisar($order, $ids);
                }
            }
        } catch (\Throwable $e) {
            /* Un aviso que no sale no puede tumbar la aceptación del pedido:
               el pedido sigue en «Para tomar» y se ve al abrir la app. */
            Log::warning('No se pudo avisar a los domiciliarios del pedido para tomar', [
                'order_id' => $order->orderSales_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // Lo llama la tanda en cola: si ya lo tomaron, avisar a los demás solo los haría correr en vano.
    /** @param  list<int>  $ids */
    public static function avisarSiSigue(int $orderId, array $ids): void
    {
        $order = OrdersSales::find($orderId);

        if ($order && self::sigueParaTomar($order)) {
            self::avisar($order, $ids);
        }
    }

    public static function sigueParaTomar(OrdersSales $order): bool
    {
        return (int) $order->state === OrdersSales::PREPARANDO && ! $order->pickup
            && ! AsignacionDeEntrega::where('sale_id', $order->orderSales_id)->whereNull('ended_at')->exists();
    }

    // Oro primero; Plata y los nuevos con puntaje después; Bronce y quien no tiene datos al final.
    /** @param  array<string, mixed>  $fila */
    public static function tanda(array $fila): int
    {
        return match (true) {
            $fila['score'] === null => 2,
            (bool) $fila['provisional'] => 1,
            $fila['tier'] === 'oro' => 0,
            $fila['tier'] === 'plata' => 1,
            default => 2,
        };
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return list<list<int>>
     */
    private static function tandas(int $negocioId, Collection $ids): array
    {
        if ($ids->count() < 2) {
            return $ids->isEmpty() ? [] : [$ids->all()];
        }

        try {
            // Con punto de guardado: en PostgreSQL un error suelto rompería la transacción del pedido.
            $filas = DB::transaction(fn () => app(DesempenoDeDomiciliarios::class)->deLaTienda($negocioId)['domiciliarios']);
        } catch (\Throwable $e) {
            Log::warning('Sin desempeño para escalonar el aviso: se avisa a todos', ['business_id' => $negocioId, 'error' => $e->getMessage()]);

            return [$ids->all()];
        }

        $tandaDe = collect($filas)->mapWithKeys(fn (array $f) => [(int) $f['domiciliary_id'] => self::tanda($f)]);
        $grupos = [];
        foreach ($ids as $id) {
            $grupos[$tandaDe[$id] ?? 2][] = $id;
        }
        ksort($grupos);

        // Las tandas vacías no cuentan: sin Oro, la Plata sale al instante y no a los diez segundos.
        return array_values($grupos);
    }

    /** @param  list<int>  $ids */
    private static function avisar(OrdersSales $order, array $ids): void
    {
        $order->loadMissing('business.domiciliaries');
        $negocio = $order->business;

        $mensaje = "Pedido #{$order->orderSales_id} listo para tomar en {$negocio->name}"
            .' · $'.number_format((float) $order->total, 0, ',', '.');

        foreach ($negocio->domiciliaries as $domiciliario) {
            // Se vuelve a mirar: en los segundos de espera pudo haber terminado por hoy.
            if (! in_array((int) $domiciliario->getKey(), $ids, true) || ! self::disponible($domiciliario)) {
                continue;
            }

            Avisos::para(
                $domiciliario->user_id,
                'pedido_para_tomar',
                $mensaje,
                [
                    'order_id' => $order->orderSales_id,
                    'business_id' => $negocio->busines_id,
                    'negocio' => $negocio->name,
                    'total' => (float) $order->total,
                ],
                titulo: 'Pedido para tomar',
            );
        }
    }

    private static function disponible(Domiciliary $domiciliario): bool
    {
        return $domiciliario->user_id && (int) $domiciliario->available === 1 && (int) $domiciliario->state === 1;
    }
}
