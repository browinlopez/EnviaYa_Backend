<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Marketing\Coupon;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Product\ProductBusiness;
use App\Support\Pesos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Las cifras que se congelan en un pedido al crearlo.
 *
 * Estaban dentro de `OrderController::store`, entre la validacion del
 * carrito y el guardado, y eran la mitad de sus 496 lineas. Sacarlas no es
 * solo higiene: es lo unico que decide dinero, y aca se puede leer entero
 * de una vez, probar sin levantar una peticion HTTP y reutilizar el dia que
 * un pedido se cree desde otro sitio —el panel, una importacion, un
 * reintento—.
 *
 * NO decide si el pedido se crea: eso sigue siendo del controlador, que es
 * quien puede responder 409 si el total ya no es el que la app prometio.
 */
class EconomiaDelPedido
{
    public function __construct(
        private readonly CouponService $cupones,
        private readonly PoliticaDeDomicilio $domicilios,
        private readonly TarifaPorDistancia $distancias,
        private readonly DescuentoPorPromocion $promociones,
        private readonly BonoDeBienvenida $bienvenida,
    ) {}

    /**
     * @param  iterable  $lineas  Lo pedido: [{product_id, amount}, ...]
     * @param  Collection  $precios  products_id => precio del servidor
     * @return array{subtotal:float,descuento:float,tarifaBase:float,rebajaDomicilio:float,domicilio:float,total:float,domiciliaryFee:float,platformFee:float,cupon:?object}
     */

    /**
     * Los precios reales, los del servidor.
     *
     * El `unit_price` NUNCA se toma del cliente: se busca el precio del
     * producto EN ESTE NEGOCIO. De paso valida que cada producto sea suyo y
     * siga activo — uno retirado desde el panel no se vende, aunque el
     * carrito del cliente todavia lo lleve dentro.
     *
     * Devuelve [precios, faltantes]. Quien llama decide que hacer con los
     * faltantes: el controlador responde 422 y no crea el pedido.
     */
    public function preciosDelServidor(iterable $lineas, int $negocioId): array
    {
        $ids = collect($lineas)->pluck('product_id')->all();

        $surtido = ProductBusiness::with('product')
            ->where('business_id', $negocioId)
            ->whereIn('product_id', $ids)
            ->where('is_active', true)
            ->whereHas('product', fn ($q) => $q->where('status', 1))
            /*
             * SIN PRECIO NO SE VENDE, TAMPOCO AL PAGAR.
             *
             * La vitrina ya escondía los productos en $0 —copiar el surtido de
             * otra tienda los deja así a propósito—, pero esta comprobación no:
             * un carrito guardado de antes de que el precio pasara a cero, o una
             * petición armada a mano, creaba el pedido con esas líneas GRATIS.
             * En producción había diez: cremas Colgate, toallas Nosotras…
             *
             * Filtrándolo acá, un producto en cero cae en «faltantes» y recibe
             * el mismo 422 que uno retirado. La app ya sabe qué hacer con eso:
             * quitarlo del carrito. Y la cotización usa este mismo método, así
             * que el total que se enseña y el que se cobra no pueden separarse.
             */
            ->where('price', '>', 0)
            ->get()
            ->keyBy('product_id');

        $precios = $surtido->map(fn ($p) => $p->price);

        $faltantes = collect($ids)->reject(fn ($id) => $precios->has($id));

        /*
         * El TERCER valor es el surtido entero, que es lo que trae la unidad
         * de venta de cada producto. Va al final a proposito: quien ya
         * destructuraba `[$precios, $faltantes]` sigue funcionando sin
         * tocarlo.
         */
        return [$precios, $faltantes, $surtido];
    }

    /**
     * CUÁNTO VALE UNA LÍNEA DEL CARRITO.
     *
     * Tres casos, y los tres fijan el precio AHORA —ninguno deja el importe
     * pendiente de lo que pese después el tendero—:
     *
     *   · por unidades  →  precio × cantidad, como siempre;
     *   · «3.000 de queso» → el importe ES lo que pidió, y el peso es la
     *     variable que resuelve el mostrador;
     *   · «500 g de tomate» → peso × precio de la unidad.
     *
     * Eso es lo que hace que el total no cambie al pesar, y con ello que no
     * haya que recalcular cobros, bloquear la pasarela ni devolver
     * diferencias. Lo que el cliente aceptó es lo que paga.
     */
    public function importeDeLinea(array $linea, $precios, $surtido = null): float
    {
        $id = (int) ($linea['product_id'] ?? 0);
        $precio = (float) ($precios[$id] ?? 0);

        $unidad = $surtido[$id]->sale_unit ?? UnidadDeVenta::UNIDAD;

        // Al 100 que paga el cliente; Bold tampoco cobra centavos y la captura compara el monto exacto.
        if (! UnidadDeVenta::esPeso($unidad)) {
            return (float) Pesos::linea($precio, (float) ($linea['amount'] ?? 0));
        }

        if (($linea['pedido_por'] ?? null) === 'valor') {
            return (float) Pesos::alCien((float) ($linea['requested_value'] ?? 0));
        }

        return (float) Pesos::alCien($precio * (float) ($linea['requested_qty'] ?? 0));
    }

    /**
     * LAS LINEAS AL PESO QUE NO DICEN CUANTO.
     *
     * Un producto que la tienda vende por kilo necesita que la peticion diga
     * o cuanta plata --«3.000 de queso»-- o cuanto peso --«500 g»--. Sin eso
     * no hay precio que calcular.
     *
     * Pasa con la app ya publicada en las tiendas, que no sabe que existen
     * esos campos. Devolverle 422 nombrando el producto es mejor que
     * inventarle un peso y cobrarle al cliente algo que no pidio.
     *
     * @return list<int> Los `product_id` incompletos.
     */
    public function lineasSinPeso(iterable $lineas, $surtido = null): array
    {
        $sinPeso = [];

        foreach ($lineas as $linea) {
            $id = (int) ($linea['product_id'] ?? 0);
            $unidad = $surtido[$id]->sale_unit ?? UnidadDeVenta::UNIDAD;

            if (! UnidadDeVenta::esPeso($unidad)) {
                continue;
            }

            $porValor = ($linea['pedido_por'] ?? null) === 'valor';
            $dato = $porValor ? ($linea['requested_value'] ?? null) : ($linea['requested_qty'] ?? null);

            if ($dato === null || (float) $dato <= 0) {
                $sinPeso[] = $id;
            }
        }

        return $sinPeso;
    }

    /**
     * LO QUE LA TIENDA NO VENDE DE ESA FORMA.
     *
     * Dos casos:
     *   · «$1.500 de X» cuando la tienda no aceptó que X se pida por valor
     *     --nadie pide «$2.000 de pechuga entera»--;
     *   · una cantidad por encima del tope de su medida: 200 kilos de queso
     *     no es un pedido, es un error de dedo.
     *
     * Devuelve el cuerpo del 422, o null si todo cabe.
     *
     * @return array{message:string,product_ids:list<int>}|null
     */
    public function lineasQueNoSePuedenPedirAsi(iterable $lineas, $surtido = null): ?array
    {
        $porValor = [];
        $demasiado = [];

        foreach ($lineas as $linea) {
            $id = (int) ($linea['product_id'] ?? 0);
            $item = $surtido[$id] ?? null;
            $unidad = $item->sale_unit ?? UnidadDeVenta::UNIDAD;

            if (! UnidadDeVenta::esPeso($unidad)) {
                continue;
            }

            if (($linea['pedido_por'] ?? null) === 'valor') {
                if (! ($item->por_valor ?? false)) {
                    $porValor[] = $id;
                }

                continue;
            }

            if ((float) ($linea['requested_qty'] ?? 0) > UnidadDeVenta::maximo($unidad)) {
                $demasiado[] = $id;
            }
        }

        if ($porValor !== []) {
            return [
                'message' => 'El negocio no vende ese producto por valor. Pídelo por cantidad.',
                'product_ids' => $porValor,
            ];
        }

        if ($demasiado !== []) {
            return [
                'message' => 'Esa cantidad es más de lo que se puede pedir de una vez.',
                'product_ids' => $demasiado,
            ];
        }

        return null;
    }

    // La categoría del surtido manda sobre la del catálogo, como en la vitrina de la tienda.
    private function subtotalDeCategoria(iterable $lineas, $precios, $surtido, int $negocioId, int $categoria): float
    {
        $lineas = collect($lineas);
        $ids = $lineas->pluck('product_id')->map(fn ($i) => (int) $i)->unique()->all();
        $deLaCategoria = DB::table('business_products as bp')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->where('bp.business_id', $negocioId)
            ->whereIn('bp.product_id', $ids)
            ->whereRaw('COALESCE(bp.category_id, p.category_id) = ?', [$categoria])
            ->pluck('bp.product_id')->map(fn ($i) => (int) $i)->all();

        return (float) $lineas
            ->filter(fn ($p) => in_array((int) ($p['product_id'] ?? 0), $deLaCategoria, true))
            ->sum(fn ($p) => $this->importeDeLinea($p, $precios, $surtido));
    }

    public function calcular(
        iterable $lineas,
        $precios,
        ?string $codigoCupon,
        int $compradorId,
        int $negocioId,
        bool $esRecogida,
        ?float $latNegocio = null,
        ?float $lonNegocio = null,
        ?float $latEntrega = null,
        ?float $lonEntrega = null,
        /*
         * El surtido, para saber en qué unidad se vende cada producto. Va al
         * final y con valor por defecto: sin él, todo se comporta como se
         * comportaba —por unidades— y ninguna llamada antigua se rompe.
         */
        $surtido = null,
        // Productos de la preorden con el precio cambiado a mano: ese precio ya es la rebaja.
        array $sinPromocion = [],
        // El conjunto de la dirección: si es el de la tienda, cobra la tarifa del mismo conjunto.
        ?int $conjuntoDeEntrega = null,
    ): array {
        $subtotal = collect($lineas)
            ->sum(fn ($p) => $this->importeDeLinea($p, $precios, $surtido));

        /*
         * Tarifa de domicilio, del panel.
         *
         * Vivía en `config/services.php`, o sea en el `.env` del servidor,
         * mientras la app llevaba su propia copia escrita en el código con
         * un comentario que pedía "mantener ambas iguales". No lo estaban:
         * subir la tarifa exigía desplegar el servidor Y publicar una
         * versión nueva en las tiendas, y entre una cosa y otra todos los
         * pedidos mostraban un total y cobraban otro.
         *
         * Se congela en el pedido al crearlo, como el reparto: cambiarla no
         * reescribe lo ya entregado.
         */
        /*
         * LA TARIFA YA NO ES PLANA.
         *
         * Antes costaba lo mismo cruzar la calle que atravesar el barrio.
         * Ahora sale de la distancia en linea recta entre la tienda y la
         * puerta, por escalones configurables desde el panel.
         *
         * Sin coordenadas —negocios y direcciones cargados antes de que esto
         * existiera— se cae a la tarifa base, que es exactamente lo que se
         * cobraba hasta hoy. Nadie paga de mas por un dato que le falta al
         * sistema.
         */
        $conjuntoTienda = $esRecogida || $conjuntoDeEntrega === null ? null
            : DB::table('businesses')->where('id', $negocioId)->value('complex_id');
        $distancia = $esRecogida
            ? ['tarifa' => 0.0, 'km' => null, 'mismo_conjunto' => false]
            : $this->distancias->entre($latNegocio, $lonNegocio, $latEntrega, $lonEntrega,
                $conjuntoTienda === null ? null : (int) $conjuntoTienda, $conjuntoDeEntrega);

        $tarifaBase = round((float) $distancia['tarifa']);
        $kmDeEntrega = $distancia['km'];

        /*
         * Cupón. El descuento se recalcula en el servidor a partir del
         * código: aceptar el monto que mande el cliente sería dejar que
         * cualquiera se ponga el descuento que quiera.
         *
         * Se resuelve ANTES del domicilio porque ahora también puede
         * afectarlo: un cupón de envío gratis no toca el subtotal, rebaja
         * la tarifa.
         */
        $deCategoria = fn (int $categoria): float => $this->subtotalDeCategoria($lineas, $precios, $surtido, $negocioId, $categoria);
        $cupon = $this->cupones->resolver($codigoCupon, $subtotal, $compradorId, $negocioId, $deCategoria);

        // El cupón de una categoría descuenta sobre lo de esa categoría, no sobre todo el carrito.
        $baseDelCupon = $cupon?->category_id ? $deCategoria((int) $cupon->category_id) : $subtotal;
        $descuentoCupon = $cupon ? $cupon->descuentoPara($baseDelCupon) : 0.0;

        /*
         * LAS PROMOCIONES DE LA TIENDA, encima del cupón.
         *
         * Cupón y promoción SÍ se suman entre ellos, a diferencia de dos
         * promociones: son dos rebajas de bolsillos distintos —el cupón lo
         * paga la plataforma, la promoción el tendero— y quitarle una al
         * cliente por tener la otra sería castigarlo por acertar.
         *
         * El tope de `subtotal` no es decorativo: un 50 % más un cupón de
         * $10.000 sobre un carrito de $12.000 daría un descuento mayor que
         * la compra, y con él un total negativo que el negocio acabaría
         * pagando de su bolsillo.
         */
        // Al peso lo dice el surtido y no la petición: omitir `pedido_por` inflaba el descuento.
        $conPromocion = collect($lineas)->reject(fn ($p) => in_array((int) ($p['product_id'] ?? 0), $sinPromocion, true)
            || UnidadDeVenta::esPeso($surtido[(int) ($p['product_id'] ?? 0)]->sale_unit ?? UnidadDeVenta::UNIDAD))->values();
        $promo = $this->promociones->paraElCarrito($negocioId, $conPromocion, $precios);

        // Bono de bienvenida: en la primera compra, un % del subtotal con tope, lo pone la plataforma.
        $bono = $this->bienvenida->evaluar($compradorId, $esRecogida);
        $descuentoBienvenida = $bono['primera'] ? $this->bienvenida->descuento($subtotal) : 0.0;

        $descuento = min($subtotal, $descuentoCupon + $promo['descuento'] + $descuentoBienvenida);

        /*
         * EL DOMICILIO SE PARTE EN TRES.
         *
         * Antes era una sola cifra y por eso no había forma de regalarlo:
         * `domiciliary_fee` salía de lo que pagaba el cliente, así que un
         * domicilio gratis era un viaje gratis para quien lo hace.
         *
         *   tarifa base   lo que cuesta el servicio
         *   domicilio     lo que PAGA el cliente (puede ser 0)
         *   subsidio      lo que pone la plataforma para cubrir la rebaja
         *
         * La rebaja sale del bolsillo de la plataforma, nunca del
         * repartidor. El costo de la promoción queda anotado en su propia
         * columna para poder medir cuánto cuesta la campaña.
         */
        $rebajaDomicilio = $this->domicilios->rebajaPara($tarifaBase, $cupon);

        // El domicilio gratis del bono sale del subsidio, no del reparto del domiciliario.
        if ($bono['gratis']) {
            $rebajaDomicilio = $tarifaBase;
        }

        $domicilio = $tarifaBase - $rebajaDomicilio;

        $total = $subtotal + $domicilio - $descuento;

        /*
         * Lo que gana el domiciliario sale de la TARIFA BASE, no de lo que
         * pagó el cliente. Es la línea que hace posible el domicilio
         * gratis: con `$domicilio` acá, una promoción le habría bajado el
         * pago a quien hace el viaje.
         *
         * Se congela: si el reparto cambia después, esta orden conserva lo
         * que se pactó al crearla.
         */
        $domiciliaryFee = round(
            $tarifaBase * (float) Ajustes::valor('operacion.reparto_domiciliario')
        );

        // ADR-009 hecho 41: sobre lo que recibe la tienda, en pesos enteros para que el neto cuadre.
        $platformFee = round(
            max(0.0, $subtotal - $this->descuentoDeLaTienda($cupon, round($descuentoCupon, 2), (float) $promo['descuento'], $descuento))
            * (float) Ajustes::valor('operacion.comision_plataforma')
        );

        return [
            'subtotal' => $subtotal,
            'descuento' => $descuento,
            // Desglosado para poder decir en pantalla de dónde sale la rebaja:
            // «Cupón −$2.000» y «Promoción −$2.500» no son lo mismo.
            'descuentoCupon' => round($descuentoCupon, 2),
            'descuentoPromo' => $promo['descuento'],
            'descuentoBienvenida' => round($descuentoBienvenida, 2),
            'promociones' => $promo['aplicadas'],
            // «Te falta una para que el tercero salga gratis».
            'promocionesCerca' => $promo['cerca'],
            'ahorroPorProducto' => $promo['porProducto'],
            'tarifaBase' => $tarifaBase,
            'rebajaDomicilio' => $rebajaDomicilio,
            'domicilio' => $domicilio,
            'total' => $total,
            'domiciliaryFee' => $domiciliaryFee,
            'platformFee' => $platformFee,
            'cupon' => $cupon,
            // Con que distancia se calculo, para poder decirlo en pantalla.
            'km' => $kmDeEntrega,
            'mismoConjunto' => $distancia['mismo_conjunto'],
            // Para que el armado otorgue o gaste créditos de domicilio.
            'bonoPrimera' => $bono['primera'],
            'bonoConsumirCredito' => $bono['gratis'] && ! $bono['primera'],
        ];
    }

    // Mismo orden que `DescuentosDeLaVenta`: cupón, promociones y al final la bienvenida, ajena.
    private function descuentoDeLaTienda(?Coupon $cupon, float $descuentoCupon, float $descuentoPromo, float $descuento): float
    {
        $delCupon = round(min($descuentoCupon, $descuento), 2);
        $deLaPromo = round(min($descuentoPromo, $descuento - $delCupon), 2);
        $pagaElla = $cupon !== null
            && DescuentoDeLaVenta::quienPagaElCupon($cupon->advertiser_id, $cupon->business_id) === 'business';

        return round(($pagaElla ? $delCupon : 0.0) + $deLaPromo, 2);
    }
}
