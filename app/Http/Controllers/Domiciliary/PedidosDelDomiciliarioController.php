<?php

declare(strict_types=1);

namespace App\Http\Controllers\Domiciliary;

use App\Http\Controllers\Controller;
use App\Http\Resources\Pedido\PedidoDeLaAppResource;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Support\PaginaOpcional;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Los pedidos de un domiciliario: los suyos y los que puede tomar.
 *
 * POR QUÉ EXISTE. La app del domiciliario pedía su lista a
 * `POST /v1/orders/business`, o sea que se descargaba los pedidos ENTEROS de
 * la tienda —con nombre, teléfono y dirección de cada comprador— y filtraba
 * en el teléfono los que eran suyos. Cuando ese endpoint se cerró a quien no
 * es dueño del negocio, el domiciliario se quedó viendo «0 de 3» y «no hay
 * pedidos por tomar» con cuatro entregas encima.
 *
 * Acá el ámbito no se pide: sale de la sesión. Un domiciliario no puede
 * consultar la lista de otro ni pasando su número.
 */
class PedidosDelDomiciliarioController extends Controller
{
    /** `orderssales.state`: 2 listo para recoger · 3 en camino · 4 entregado. */
    /*
     * LOS ESTADOS VIENEN DE `OrdersSales`, no de una copia privada.
     * Estaban declarados aqui y en otras ocho clases: la misma decision
     * tomada nueve veces. Ver la cabecera de esas constantes en el modelo.
     */
    private const POR_TOMAR = 2;

    /*
     * SIN CONSTRUCTOR. Aqui se inyectaba el presentador para llamar a su
     * `formatear()`; la forma de la respuesta vive ahora en
     * `PedidoDeLaAppResource`, asi que no queda nada que inyectar. De la
     * clase vieja se sigue leyendo —estaticamente— la lista de relaciones a
     * precargar, que es lo unico que le queda y lo unico que le corresponde.
     */

    public function mios(Request $request)
    {
        $domiciliary = Domiciliary::with('businesses')
            ->where('user_id', $request->user()->user_id)
            ->first();

        if (! $domiciliary) {
            return response()->json([
                'message' => 'Esta cuenta no es de un domiciliario.',
            ], 403);
        }

        $negocios = $domiciliary->businesses->pluck('busines_id')->all();

        /*
         * MÍOS: los que ya me asignaron, en camino o entregados.
         *
         * Van con los datos del comprador porque tengo que llegar a su puerta
         * —y llamarlo si no encuentro el timbre—.
         */
        $mios = OrdersSales::queLleva($domiciliary->id)
            /* Y los que estoy DEVOLVIENDO: los llevo encima hasta que el
               negocio confirma que los recibió. */
            ->enEstado([OrdersSales::EN_CAMINO, OrdersSales::ENTREGADO, OrdersSales::DEVOLVIENDO])
            ->confirmados()
            ->get();

        /*
         * POR TOMAR: listos en alguna de MIS tiendas y sin nadie asignado.
         *
         * Estos van SIN los datos de la persona: todavía no tengo nada que ver
         * con ese pedido. Veo de qué tienda es, cuánto suma y cuánto gano, que
         * es lo que hace falta para decidir si lo tomo. Al tomarlo pasa a la
         * lista de arriba y ahí sí llega la dirección.
         */
        $porTomar = $negocios
            ? OrdersSales::whereIn('sales.business_id', $negocios)
                ->enEstado(self::POR_TOMAR)
                ->whereDoesntHave('asignaciones', fn ($q) => $q->whereNull('ended_at'))
                /*
                 * SIN LOS QUE SE RECOGEN EN LA TIENDA: ahí no hay nada que
                 * llevar. Se le ofrecían al domiciliario como «Sin nombre ·
                 * Dirección no registrada», porque no tienen dirección.
                 */
                ->where('sales.fulfillment_type', 'delivery')
                ->confirmados()
                /*
                 * SIN LAS DEL COMPRADOR, porque esta mitad no las enseña.
                 *
                 * `formatear($o, false, ...)` —el `false` de abajo— devuelve
                 * `buyer => null` y `delivery_address => null`, que es el
                 * sentido de esta lista: un pedido que no he tomado no me dice
                 * de quién es ni a dónde va. Aun así se precargaban: el
                 * comprador, su usuario, la dirección y sus tres hermanas se
                 * traían de la base para tirarlas al serializar.
                 *
                 * Medido: esta ruta hacía 34 consultas y seis eran estas. La
                 * respuesta no cambia —esos campos ya salían nulos—.
                 */
                ->get()
            : new Collection;

        // Lo común de las dos listas se carga de una vez; lo del comprador, solo para las mías.
        (new Collection([...$mios->all(), ...$porTomar->all()]))->load(PedidoDeLaAppResource::relacionesSinComprador());
        $mios->load(array_values(array_diff($this->relaciones(), PedidoDeLaAppResource::relacionesSinComprador())));

        /*
         * SIN LA COMISION, en los dos casos. El domiciliario ve lo que tiene
         * que cobrarle al cliente y lo que le debe a la tienda, que es lo que
         * necesita para trabajar; lo que gana se le paga y se le cuadra por
         * otro lado. El tercer `false` es eso.
         */
        PedidoDeLaAppResource::precargar($mios);
        $pedidos = $mios
            ->map(fn (OrdersSales $o) => (new PedidoDeLaAppResource($o, true, false))->resolve())
            ->concat(
                $porTomar->map(
                    fn (OrdersSales $o) => (new PedidoDeLaAppResource($o, false, false))->resolve()
                )
            )
            ->values();

        $resumen = [
            'en_camino' => $mios->where('state', OrdersSales::EN_CAMINO)->count(),
            'entregados' => $mios->where('state', OrdersSales::ENTREGADO)->count(),
            'devolviendo' => $mios->where('state', OrdersSales::DEVOLVIENDO)->count(),
            'por_tomar' => $porTomar->count(),
        ];
        // Por páginas, la misma lista en el mismo orden; el resumen sigue contando todo.
        if (PaginaOpcional::pideTanda($request)) {
            return response()->json(['message' => 'Pedidos del domiciliario'] + PaginaOpcional::deLista($request, $pedidos) + ['resumen' => $resumen]);
        }

        return response()->json([
            'message' => 'Pedidos del domiciliario',
            // La app arma su pantalla con una sola lista y la reparte por
            // estado, igual que hacía con la de la tienda. Se conserva el
            // nombre `orders` para no tener que tocar el hook.
            'orders' => $pedidos,
            'resumen' => $resumen,
        ]);
    }

    /** Lo que el presentador necesita cargado para no disparar N+1. */
    /**
     * Las declara `PedidoDeLaAppResource`, que es quien las lee.
     *
     * Esta lista estaba completa y la del otro controlador que usa el mismo
     * presentador no: le faltaba `domiciliary.user`. Dos copias de la misma
     * lista es tenerla mal en una de las dos.
     */
    private function relaciones(): array
    {
        return PedidoDeLaAppResource::relaciones();
    }
}
