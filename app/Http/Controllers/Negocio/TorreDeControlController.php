<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Resources\Domiciliario\DomiciliarioEnElTableroResource;
use App\Models\Business;
use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\CustodiaDeEfectivo;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LA TORRE DE CONTROL DE LA FLOTA
 *
 * Una sola llamada que responde las tres preguntas que el tendero se hace
 * mirando la calle: quién está repartiendo, qué lleva encima cada uno y cuánta
 * plata carga.
 *
 * POR QUÉ UNA SOLA Y NO LAS QUE YA HAY. Los datos existen repartidos —la flota
 * en `/negocio/domiciliarios`, la posición en `/orders/geolocation/latest`, los
 * pedidos en `/negocio/pedidos`—, pero la torre se refresca sola cada pocos
 * segundos: con seis domiciliarios serían ocho llamadas por vuelta, y el
 * servidor acabaría atendiendo la misma pantalla seis veces.
 *
 * LA POSICIÓN VIAJA CON SU EDAD, SIEMPRE.
 *
 * Es lo más importante de este archivo, y sigue siéndolo ahora que el teléfono
 * reporta durante todo el turno. El reporte en segundo plano no garantiza nada:
 * el sistema operativo mata el servicio cuando quiere, el permiso se puede
 * revocar desde la propia app —el acuerdo lo promete y la pantalla existe—, y
 * fuera del turno NO se reporta porque el acuerdo dice que no. Un pin quieto en
 * el mapa no significa una moto quieta.
 *
 * Por eso no se devuelve la coordenada a secas sino `hace_minutos` al lado, y
 * la pantalla está obligada a enseñarlo. Una torre que pinta pines sin edad es
 * peor que no tener torre: el tendero llama a regañar a alguien que va
 * manejando.
 */
class TorreDeControlController extends Controller
{
    /**
     * Cuánto hacia atrás se busca la última posición.
     *
     * Media jornada. Más atrás la coordenada ya no dice dónde está nadie —dice
     * dónde estuvo ayer—, y enseñarla con «hace 19 horas» al lado solo llena la
     * pantalla de ruido. Fuera de la ventana se devuelve `null`, que la
     * pantalla cuenta como «sin posición».
     */
    /*
     * LOS ESTADOS VIENEN DE `OrdersSales`, no de una copia privada.
     * Estaban declarados aqui y en otras ocho clases: la misma decision
     * tomada nueve veces. Ver la cabecera de esas constantes en el modelo.
     */
    private const HORAS_DE_POSICION = 12;

    public function __construct(private CustodiaDeEfectivo $custodia) {}

    public function index(Request $request)
    {
        /** @var Business $negocio */
        $negocio = $request->attributes->get('negocio');
        $negocio->loadMissing('domiciliaries.user');

        $flota = $negocio->domiciliaries;
        $ids = $flota->pluck('domiciliary_id')->map(fn ($id) => (int) $id)->all();

        $pedidos = $this->pedidosABordo((int) $negocio->busines_id, $ids);
        $posicion = $this->ultimaPosicion($ids);
        $tope = $negocio->max_courier_cash !== null ? (float) $negocio->max_courier_cash : null;
        $simultaneos = (int) Ajustes::valor('operacion.entregas_simultaneas');

        /*
         * EL EFECTIVO DE TODA LA FLOTA, EN UNA CONSULTA.
         *
         * Aquí se llamaba a `saldo()` dentro del recorrido: una consulta por
         * moto. Medido, esta ruta hacía 33 consultas para una flota de diez y
         * diez eran esta misma línea. La torre se recarga cada quince segundos
         * mientras el panel está abierto, así que no es una vez: es diez
         * consultas cada quince segundos por cada tendero con la pantalla
         * puesta.
         *
         */
        $saldos = $this->custodia->saldosDe($ids);

        $torre = $flota->map(function ($d) use ($pedidos, $posicion, $tope, $saldos) {
            $id = (int) $d->domiciliary_id;
            $suyos = $pedidos->get($id, collect());
            $efectivo = round($saldos[$id] ?? 0.0, 2);

            return (new DomiciliarioEnElTableroResource(
                $d,
                id: $id,
                suyos: $suyos,
                efectivo: $efectivo,
                tope: $tope,
                posicion: $posicion->get($id),
            ))->resolve();
        });

        return response()->json([
            'busines_id' => (int) $negocio->busines_id,
            'actualizado' => now()->toIso8601String(),
            'tope_efectivo' => $tope,
            'maximo_simultaneos' => $simultaneos > 0 ? $simultaneos : null,
            /*
             * La pantalla no tiene que saber cuántas horas atrás se buscó: se
             * le dice, y así el texto de «sin posición» puede ser concreto en
             * vez de un «no sabemos» que no explica nada.
             */
            'horas_de_posicion' => self::HORAS_DE_POSICION,
            'flota' => $torre->values(),
        ]);
    }

    /**
     * Lo que cada uno lleva encima, agrupado por domiciliario.
     *
     * Solo pedidos DE ESTA TIENDA: un domiciliario puede repartir para varias,
     * y lo que lleve de la tienda de al lado no es asunto de este tendero.
     * El efectivo sí es el total, porque el tope de la bolsa es uno solo —y es
     * lo que decide si se le puede despachar otro contra entrega—.
     *
     * @param  list<int>  $ids
     *                          La clave de fuera es `int|string` y no `int`: `groupBy()` devuelve las
     *                          claves tal como las da el motor, y un `domiciliary_id` puede llegar
     *                          como cadena. Decia `int` y nadie lo notaba porque la relacion de
     *                          `OrdersSales` no estaba tipada y PHPStan no podia ver lo que sale.
     * @return Collection<int|string, Collection<int, array{
     *     domiciliary_id: int, orderSales_id: int, cliente: string|null,
     *     telefono: string|null, direccion: string|null,
     *     recoge_en_tienda: bool, total: float,
     *     productos: Collection<int, array{nombre: string, cantidad: float, unidad: string}>,
     *     en_efectivo: bool, despachado_el: string|null, minutos: int|null,
     * }>>
     */
    private function pedidosABordo(int $businessId, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return OrdersSales::where('sales.business_id', $businessId)
            ->enEstado(OrdersSales::EN_CAMINO)
            ->whereHas('asignaciones', fn ($q) => $q->whereNull('ended_at')->whereIn('courier_id', $ids))
            ->with(['buyer.user', 'address', 'details.product:id,name,image', 'domiciliary'])
            ->get()
            ->map(fn (OrdersSales $o) => [
                'domiciliary_id' => (int) $o->domiciliary_id,
                'orderSales_id' => (int) $o->orderSales_id,
                'cliente' => $o->buyer?->user?->name,
                'telefono' => $o->buyer?->user?->phone,
                'direccion' => $o->pickup
                    ? null
                    : (trim(implode(', ', array_filter([
                        $o->address?->street,
                        $o->address?->address,
                    ]))) ?: null),
                'recoge_en_tienda' => (bool) $o->pickup,
                'total' => (float) $o->total,
                /*
                 * Qué lleva: el tendero llama al domiciliario o al cliente
                 * con el pedido en la mano, no con un número de orden.
                 */
                'productos' => $o->details->map(fn ($d) => [
                    'nombre' => $d->product?->name ?? 'Producto',
                    'cantidad' => (float) ($d->qty_final ?? $d->amount),
                    'unidad' => $d->sale_unit,
                ])->values(),
                /*
                 * Si va contra entrega. Es lo que convierte un pedido en plata
                 * encima, y por eso el tendero necesita distinguirlo de un
                 * pedido ya pagado al mirar la fila.
                 */
                'en_efectivo' => (int) $o->methods_id === 1,
                /* `?->` y no `optional()`: lo mismo en tiempo de ejecucion,
                   pero `optional()` devuelve `mixed` y con eso el tipo de
                   retorno de este metodo no se puede declarar --los
                   genericos de Collection son invariantes y piden el tipo
                   exacto-. */
                'despachado_el' => $o->dispatched_at?->toIso8601String(),
                'minutos' => $o->dispatched_at
                    ? (int) $o->dispatched_at->diffInMinutes(now())
                    : null,
            ])
            ->groupBy('domiciliary_id');
    }

    // La última posición sale de `v_courier_current_locations`: una fila por moto, por índice.
    /**
     * @param  list<int>  $ids
     * @return Collection<int, array{latitude: float, longitude: float, orderSales_id: int, at: string, hace_minutos: int}>
     */
    private function ultimaPosicion(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $corte = now()->subHours(self::HORAS_DE_POSICION);

        return DB::table('v_courier_current_locations')
            ->whereIn('courier_id', $ids)
            ->get()
            // Más vieja que la ventana no dice dónde está nadie: la pantalla la cuenta como «sin posición».
            ->filter(fn ($p) => Carbon::parse($p->created_at)->gte($corte))
            ->mapWithKeys(function ($p) {
                $cuando = Carbon::parse($p->created_at);

                return [(int) $p->courier_id => [
                    'latitude' => (float) $p->latitude,
                    'longitude' => (float) $p->longitude,
                    'orderSales_id' => (int) $p->sale_id,
                    'at' => $cuando->toIso8601String(),
                    // Con el reloj del servidor: el del navegador del tendero puede estar corrido.
                    'hace_minutos' => (int) $cuando->diffInMinutes(now()),
                ]];
            });
    }
}
