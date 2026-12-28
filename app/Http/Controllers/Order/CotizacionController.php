<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Exceptions\CuponQueNoAplica;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Rules\SaldoAUsar;
use App\Services\CuentaDeLaPreorden;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\EconomiaDelPedido;
use App\Services\IntentoAnteriorDelCobro;
use App\Services\PreordenDelChat;
use App\Services\TarifaPorDistancia;
use App\Support\TiendaCerrada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CUÁNTO VA A COSTAR ESTE CARRITO, ANTES DE PEDIRLO
 *
 * POR QUÉ EXISTE. La app calculaba el total ella sola: sumaba precios y le
 * añadía el domicilio. Mientras las cifras eran dos —precio y tarifa— se pudo
 * sostener, y aun así costó un fallo caro: la tarifa vivía escrita en la app y
 * en el servidor, se prometían $2.000 y se cobraban $14.000.
 *
 * Ahora las cifras son seis, y una de ellas —el descuento por promociones—
 * depende de reglas que solo el servidor conoce: qué promociones están
 * vigentes, cuál rebaja más, cuántas unidades hacen falta. Duplicar eso en la
 * app es garantizar que un día digan cosas distintas, y en un carrito «decir
 * cosas distintas» significa cobrar de más.
 *
 * Así que el carrito PREGUNTA en vez de calcular. Devuelve exactamente el
 * mismo desglose que se va a congelar en el pedido, porque lo produce el mismo
 * `EconomiaDelPedido` que usa `store`.
 *
 * NO CREA NADA ni reserva stock: es una consulta. Se puede llamar en cada
 * cambio del carrito sin dejar rastro.
 */
class CotizacionController extends Controller
{
    public function __construct(
        private EconomiaDelPedido $economia,
        private TarifaPorDistancia $distancias,
    ) {}

    public function cotizar(Request $request)
    {
        // Las mismas dos grafías que acepta `store`: la app manda
        // `business_id` y `quantity`; el contrato viejo, `busines_id` y
        // `amount`.
        if (! $request->filled('busines_id') && $request->filled('business_id')) {
            $request->merge(['busines_id' => $request->input('business_id')]);
        }

        $request->merge([
            'products' => collect($request->input('products', []))
                ->map(fn ($p) => [
                    'product_id' => $p['product_id'] ?? null,
                    'amount' => $p['amount'] ?? $p['quantity'] ?? null,
                    /*
                     * LO QUE HACE FALTA PARA VENDER AL PESO, y nada mas.
                     *
                     * Esta normalizacion aplasta cada linea: lo que no se
                     * nombre aca se descarta en silencio. `amount` sigue
                     * viajando SIEMPRE --tambien en una linea por peso, donde
                     * vale 1-- para que la app ya publicada en las tiendas
                     * siga pidiendo igual.
                     */
                    'pedido_por' => $p['pedido_por'] ?? null,
                    'requested_qty' => $p['requested_qty'] ?? null,
                    'requested_value' => $p['requested_value'] ?? null,
                ])->all(),
        ]);

        $request->validate([
            'busines_id' => 'required|integer|exists:businesses,id',
            'products' => 'required|array|min:1',
            // Pagar una preorden repitiendo una línea se llevaría el doble al precio pactado.
            'products.*.product_id' => 'required|integer'.($request->filled('preorder_message_id') ? '|distinct' : ''),
            'products.*.amount' => 'required|integer|min:1|max:1000',
            /*
             * El peso va en campos propios y `amount` se queda entero: migrar
             * esa regla a decimal cambiaria el significado de veintidos sitios
             * que la dan por hecha, en silencio.
             */
            'products.*.pedido_por' => 'sometimes|nullable|in:valor,cantidad',
            'products.*.requested_qty' => 'sometimes|nullable|numeric|min:0.001|max:5000',
            'products.*.requested_value' => 'sometimes|nullable|numeric|min:100|max:1000000',
            'address_id' => 'sometimes|nullable|integer',
            'pickup' => 'sometimes|boolean',
            'coupon_code' => 'sometimes|nullable|string|max:40',
            'preorder_message_id' => 'sometimes|nullable|integer',
            'usar_saldo_a_favor' => ['sometimes', 'nullable', new SaldoAUsar],
        ]);

        $business = Business::find($request->busines_id);

        // Sin esto el carrito mostraba un total listo para pagar en una tienda que no lo va a recibir.
        if ($cerrada = TiendaCerrada::rechazo($business)) {
            return $cerrada;
        }

        $esRecogida = (bool) $request->boolean('pickup');

        [$precios, $faltantes, $surtido] = $this->economia->preciosDelServidor(
            $request->products,
            (int) $business->busines_id,
        );

        $comprador = DB::table('buyers')->where('user_id', $request->user()?->user_id)->value('id');

        // Como al pedir: el intento sin pagar se anula antes de calcular, y aquí se deshace al final.
        return app(IntentoAnteriorDelCobro::class)->comoSiSeSoltara(
            $comprador !== null ? (int) $comprador : null,
            (int) $business->busines_id,
            fn () => $this->cotizarCon($request, $business, $precios, $faltantes, $surtido, $esRecogida),
        );
    }

    /**
     * @param  Collection<int, mixed>  $precios
     * @param  Collection<int, mixed>  $faltantes
     * @param  Collection<int, mixed>  $surtido
     */
    private function cotizarCon(
        Request $request,
        Business $business,
        Collection $precios,
        Collection $faltantes,
        Collection $surtido,
        bool $esRecogida,
    ): JsonResponse {
        // La dirección tiene que ser de quien pregunta: sin esta comprobación
        // se podría averiguar la tarifa —y por tanto la distancia— hasta la
        // puerta de cualquiera pasando números.
        $direccion = null;

        if (! $esRecogida && $request->filled('address_id')) {
            $direccion = DB::table('user_addresses')
                ->where('id', $request->address_id)
                ->where('user_id', $request->user()->user_id)
                ->first();
        }

        // El carrito de una preorden cotiza lo confirmado, o le dice que vuelva al chat.
        if ($request->filled('preorder_message_id')) {
            $preorden = app(PreordenDelChat::class)->paraPagar(
                (int) $request->input('preorder_message_id'),
                (int) $request->user()?->user_id,
                (int) $business->busines_id,
                $request->products,
            );
            if (is_string($preorden)) {
                return PreordenDelChat::respuestaQueNoSePaga($preorden, (int) $request->input('preorder_message_id'));
            }
            app(PreordenDelChat::class)->soltarIntentoAnterior(
                isset($preorden[1]['order_id']) ? (int) $preorden[1]['order_id'] : null,
            );

            // La misma cuenta que pinta la tarjeta y que cobra el pedido: no se arma con las líneas de la app.
            try {
                $cuenta = app(CuentaDeLaPreorden::class)->cotizar(
                    $preorden[2],
                    $esRecogida,
                    [
                        $direccion?->latitude !== null ? (float) $direccion->latitude : null,
                        $direccion?->longitude !== null ? (float) $direccion->longitude : null,
                        $direccion?->complex_id !== null ? (int) $direccion->complex_id : null,
                    ],
                    $request->input('coupon_code'),
                );
            } catch (CuponQueNoAplica $e) {
                return response()->json(['message' => $e->getMessage()], $e->estado);
            }

            return $this->respuesta($cuenta['cifras'], $esRecogida, $cuenta['faltantes'], $this->saldo($request, $business, $cuenta['cifras']));
        }

        /*
         * Un producto que ya no se vende NO tumba la cotización.
         *
         * `store` responde 422 y no crea el pedido, que es lo correcto al
         * pedir. Acá lo correcto es lo contrario: el carrito tiene que poder
         * pintar el total de lo que sí queda y decir qué se cayó, en vez de
         * quedarse en blanco mientras el cliente mira.
         */
        $vigentes = collect($request->products)
            ->filter(fn ($p) => $precios->has((int) $p['product_id']))
            ->values()
            ->all();

        if ($vigentes === []) {
            return response()->json([
                'message' => 'Ninguno de esos productos sigue disponible en el negocio.',
                'no_estan' => $faltantes->values(),
            ], 422);
        }

        /*
         * El mismo chequeo que al pedir. Si la cotizacion no lo hiciera, el
         * carrito pintaria un total calculado sin peso y `store` lo tumbaria
         * con un 409 por total cambiado.
         */
        $sinPeso = $this->economia->lineasSinPeso($vigentes, $surtido);

        if ($sinPeso !== []) {
            return response()->json([
                'message' => 'Actualiza la app para comprar productos que se venden al peso.',
                'product_ids' => $sinPeso,
            ], 422);
        }

        if ($fuera = $this->economia->lineasQueNoSePuedenPedirAsi($vigentes, $surtido)) {
            return response()->json($fuera, 422);
        }

        // Un cupón que no procede se dice como al pedir (422), no como un 500.
        try {
            $cifras = $this->economia->calcular(
                $vigentes,
                $precios,
                $request->input('coupon_code'),
                (int) $request->user()->user_id,
                (int) $business->busines_id,
                $esRecogida,
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $direccion?->latitude !== null ? (float) $direccion?->latitude : null,
                $direccion?->longitude !== null ? (float) $direccion?->longitude : null,
                $surtido,
                conjuntoDeEntrega: $direccion?->complex_id !== null ? (int) $direccion->complex_id : null,
            );
        } catch (CuponQueNoAplica $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return $this->respuesta($cifras, $esRecogida, $faltantes, $this->saldo($request, $business, $cifras));
    }

    /**
     * @param  array<string, mixed>  $cifras
     * @return array{disponible: float, aplicado: float, puede_usar: bool}
     */
    private function saldo(Request $request, Business $business, array $cifras): array
    {
        $saldos = app(SaldoAFavor::class);
        $userId = (int) $request->user()?->user_id;
        $disponible = $saldos->saldo((int) $business->busines_id, $userId);
        // Lo que se aplicaría al pedir con lo mismo; al pedir se vuelve a revisar con la cuenta bloqueada.
        $aplicado = $saldos->aplicable((int) $business->busines_id, $userId, (float) $cifras['total'], $request->input('usar_saldo_a_favor'));

        return ['disponible' => $disponible, 'aplicado' => $aplicado, 'puede_usar' => $disponible > 0];
    }

    /**
     * @param  array<string, mixed>  $cifras
     * @param  Collection<int, mixed>  $faltantes
     * @param  array{disponible: float, aplicado: float, puede_usar: bool}  $saldo
     */
    private function respuesta(array $cifras, bool $esRecogida, Collection $faltantes, array $saldo): JsonResponse
    {
        return response()->json([
            'subtotal' => round($cifras['subtotal'], 2),
            'descuento' => $cifras['descuento'],
            'descuento_cupon' => $cifras['descuentoCupon'],
            'descuento_promo' => $cifras['descuentoPromo'],
            'descuento_bienvenida' => $cifras['descuentoBienvenida'],
            'promociones' => $cifras['promociones'],
            'promociones_cerca' => $cifras['promocionesCerca'],
            // Lo que rebaja cada producto: la pre-orden no trae la promoción y su línea no se tachaba.
            'ahorros' => collect($cifras['ahorroPorProducto'])
                ->map(fn (float $ahorro, int $id) => ['product_id' => $id, 'ahorro' => $ahorro])->values(),
            'domicilio' => round($cifras['domicilio'], 2),
            'total' => round($cifras['total'], 2),
            // El saldo a favor en esta tienda y lo que se paga con otro medio después de usarlo.
            'saldo_a_favor' => $saldo,
            'total_a_pagar' => round($cifras['total'] - $saldo['aplicado'], 2),
            'distancia_km' => $cifras['km'],
            // La tienda está en el conjunto de la dirección: el domicilio es el del mismo conjunto.
            'mismo_conjunto' => $cifras['mismoConjunto'] ?? false,
            /*
             * Si reparte hasta acá. El carrito ya lo comprobaba por su cuenta
             * con `in_range` del listado, que es una foto del momento en que
             * se cargó; esto es el dato de ahora y de esta dirección.
             */
            'reparte' => $esRecogida || $cifras['km'] === null
                ? true
                : $this->distancias->reparteHasta($cifras['km']),
            // Lo que se cayó del carrito, para poder decirlo.
            'no_estan' => $faltantes->values(),
        ]);
    }
}
