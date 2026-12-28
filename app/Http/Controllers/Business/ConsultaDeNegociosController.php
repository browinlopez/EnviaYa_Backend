<?php

declare(strict_types=1);

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\VerNegocioRequest;
use App\Http\Resources\Negocio\NegocioDelListadoResource;
use App\Http\Resources\Negocio\PropietarioResource;
use App\Http\Resources\Negocio\ResenaDelNegocioResource;
use App\Http\Resources\Producto\ProductoDeLaFichaResource;
use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Http\Resources\Promocion\PromocionDeLaFichaResource;
use App\Models\Business;
use App\Models\Promotion;
use App\Models\User;
use App\Services\Inventario\VentaConInventario;
use App\Services\Negocios\HorarioDelNegocio;
use App\Services\Negocios\ModulosDeLaTienda;
use App\Services\PlazoPorDistancia;
use App\Services\TarifaPorDistancia;
use App\Support\ProductTypeSchema;
use Illuminate\Http\Request;

class ConsultaDeNegociosController extends Controller
{
    /*
     * Sin el presentador: la forma de cada pieza vive en su Resource. Las dos
     * del producto —la de la vitrina y la de los destacados— son DISTINTAS, y
     * la diferencia esta medida en la cabecera de `ProductoDestacadoResource`.
     */
    public function __construct(private readonly TarifaPorDistancia $distancias,
        private readonly PlazoPorDistancia $plazos) {}

    use ComprobarPertenencia;

    // Listar todos los negocios con dueños y municipio
    public function index(Request $request)
    {
        // La app quita user_id del cuerpo: si no viene, usamos el de la sesión para cargar afiliaciones.
        $userId = $request->input('user_id') ?? $request->user()?->user_id;
        $affiliatedIds = [];
        $userAuthenticated = false;

        /*
         * DÓNDE ESTÁ QUIEN PREGUNTA.
         *
         * Opcional a propósito: sin coordenadas la respuesta es la de siempre,
         * con todos los negocios y sin distancias. La app las manda cuando
         * tiene la ubicación o una dirección elegida.
         */
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lon = $request->filled('lng') ? (float) $request->input('lng') : null;
        // El conjunto de la dirección elegida: en las tiendas de ese conjunto, el domicilio del conjunto.
        $conjunto = $request->filled('complex_id') ? (int) $request->input('complex_id') : null;

        // Si se envía el user_id, validamos y cargamos afiliaciones
        if ($userId) {
            $validated = $request->validate([
                'user_id' => 'integer|exists:users,id',
            ]);

            // La afiliación desbloquea precios: solo cuenta la de la sesión, nunca la del cuerpo.
            $userId = $this->cuentaDeQuienPregunta($request, $userId);
        }

        if ($userId) {
            $user = User::with('affiliatedBusinesses')->findOrFail($userId);
            $affiliatedIds = $user->affiliatedBusinesses->pluck('busines_id')->toArray();
            $userAuthenticated = true;
        }

        /*
         * Solo negocios activos.
         *
         * `state` existía en la tabla pero nadie lo consultaba: el panel
         * permitía marcar una tienda como inactiva y seguía apareciendo en la
         * app como si nada. Desactivar tiene que sacarla del catálogo o no
         * sirve de nada.
         */
        /*
         * Solo productos activos.
         *
         * `products.state` se devolvía pero no se filtraba en ningún sitio, así
         * que retirar un producto desde el panel lo dejaba a la venta en la
         * app. Se filtra al cargar la relación y no al mapear, para no traerlos
         * siquiera.
         */
        /*
         * EN MODO LIGERO NO SE CARGAN LAS RESEÑAS NI LOS PRODUCTOS.
         *
         * `light=1` es lo que pide la app al arrancar, y su respuesta ya
         * devuelve `'products' => []` y `'reviews' => []`. Pero el `with` era
         * incondicional: el servidor cargaba TODOS los productos activos y
         * TODAS las reseñas de cada tienda del catálogo, los recorría, y los
         * tiraba al serializar.
         *
         * Medido con seis tiendas: 5 consultas en los dos modos. Lo que cuesta
         * no son las dos consultas de más —son dos, no dos por tienda— sino lo
         * que traen: con cien tiendas de cien productos, `light` hidrataba
         * diez mil modelos de Eloquent para no enseñar ninguno. Y es la
         * llamada de más tráfico de la plataforma.
         *
         * `indexByQualification()` ya lo hacía así. Esto era la asimetría: el
         * mismo parámetro ahorraba trabajo en un endpoint y no en el otro.
         */
        $ligero = $request->boolean('light');

        $relaciones = ['owners', 'municipality'];
        // El surtido es del módulo de catálogo, que aún no está en la V3: sin él viaja vacío.
        $sinCatalogo = $ligero;

        if (! $ligero) {
            $relaciones['reviews'] = fn ($q) => $q;
        }

        if (! $sinCatalogo) {
            $relaciones['products'] = fn ($q) => $q->where('products.status', 1);
        }

        $businesses = Business::with($relaciones)
            ->where('is_active', true)
            // Trae el horario resuelto en la consulta, para no preguntarlo una vez por tienda.
            ->conAbierto()
            ->when(count($affiliatedIds) > 0, function ($q) use ($affiliatedIds) {
                // CASE en vez del FIELD() de MySQL; enteros de la base, así que van pegados sin riesgo.
                $casos = collect(array_values($affiliatedIds))
                    ->map(fn ($id, $i) => 'WHEN '.(int) $id.' THEN '.($i + 1))->implode(' ');
                $q->orderByRaw("CASE id {$casos} ELSE 0 END DESC");
            })
            ->orderBy('name')
            ->get();

        /*
         * EL MODO LIGERO, TAMBIEN ACA.
         *
         * Este es el listado que abre un comprador CON SESION, y viajaba
         * siempre con el catalogo entero de cada negocio: 105 KB medidos con la
         * base de demostracion —29 productos y sus reseñas por tienda— para
         * pintar seis tarjetas que solo enseñan nombre, categoria, nota y
         * domicilio. En un telefono con datos eso se paga cada vez que se abre
         * el inicio, y se vuelve a pagar al cambiar de direccion.
         *
         * Ademas es la unica peticion que fallaba de forma intermitente en el
         * emulador: la mas pesada, cortandose a medias. Es exactamente el
         * sintoma que ya describia `ListadoLigeroTest` para el otro listado.
         *
         * `indexByQualification` ya tenia la bandera; aca se habia quitado al
         * arreglar un 500 —la closure capturaba una variable que no existia— y
         * nadie la volvio a poner bien. Va OPCIONAL, como alli: las versiones
         * de la app ya instaladas siguen recibiendo el catalogo y no se quedan
         * con la ficha vacia.
         *
         * Se lee arriba, antes de armar la consulta, porque ahora tambien
         * decide QUE SE CARGA y no solo que se serializa.
         */
        $formatted = $businesses->map(function ($business) use ($affiliatedIds, $userId, $lat, $lon, $conjunto, $ligero, $sinCatalogo) {
            $isAffiliated = in_array($business->busines_id, $affiliatedIds);

            /*
             * A cuánto está y cuánto costaría traer de acá.
             *
             * Se calcula por negocio porque cada tienda está en un sitio: la
             * misma persona paga $2.000 en la de la esquina y $4.000 en la de
             * tres kilómetros. Enseñarlo en la lista evita la sorpresa al
             * llegar al carrito.
             */
            $km = $this->distancias->kilometros(
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $lat,
                $lon,
            );

            return (new NegocioDelListadoResource(
                $business,
                reparto: [
                    'distance_km' => $km === null ? null : round($km, 2),
                    'delivery_fee' => $this->distancias->paraElPedido($km, $business->complex_id === null ? null : (int) $business->complex_id, $conjunto)['tarifa'],
                    'delivery_time_minutes' => $this->plazos->minutosPara($km),
                    'in_range' => $this->distancias->reparteHasta($km),
                ],
                productos: $sinCatalogo
                    ? []
                    : ProductoDelNegocioResource::deLaTienda($business, $isAffiliated, $userId),
                resenas: $ligero
                    ? []
                    : ResenaDelNegocioResource::collection($business->reviews)->resolve(),
                estaAfiliado: $isAffiliated,
                // Este listado NO manda `description`; el de calificacion si.
                conDescripcion: false,
            ))->resolve();
        });

        /*
         * Los más cerca primero, y NUNCA se esconde ninguno.
         *
         * Quien vive donde todavía no hay cobertura tiene que poder ver qué
         * tiendas existen y dónde están —para saber si le sirve alguna, o
         * simplemente para ubicarlas—. Filtrarlas dejaría una pantalla vacía
         * sin explicación, que es la peor forma de decir "no llegamos a tu
         * zona". Se ordenan y se marca cuál queda fuera; decidir qué hacer con
         * eso es de la pantalla.
         */
        if ($lat !== null && $lon !== null) {
            $formatted = $formatted
                ->sortBy(fn ($n) => $n['distance_km'] ?? INF)
                ->values();
        }

        // Las cerradas también salen, para saber que existen y cuándo abren; van detrás de las abiertas.
        $formatted = $formatted->sortBy(fn ($n) => $n['accepting_orders'] ? 0 : 1)->values();

        return response()->json([
            'user_authenticated' => $userAuthenticated,
            // Si es false, la app dice "no hay tiendas que repartan a tu zona"
            // y enseña igual la lista, ordenada de la más cercana en adelante.
            'hay_cercanos' => $formatted->contains(fn ($n) => $n['in_range'] ?? false),
            'businesses' => $formatted,
        ]);
    }

    public function indexByQualification(Request $request)
    {
        // La app quita user_id del cuerpo: si no viene, usamos el de la sesión para cargar afiliaciones.
        $userId = $request->input('user_id') ?? $request->user()?->user_id;
        $affiliatedIds = [];
        $userAuthenticated = false;

        // Si se envía user_id, validamos y cargamos afiliaciones
        if ($userId) {
            $validated = $request->validate([
                'user_id' => 'integer|exists:users,id',
            ]);

            // La afiliación desbloquea precios: solo cuenta la de la sesión, nunca la del cuerpo.
            $userId = $this->cuentaDeQuienPregunta($request, $userId);
        }

        if ($userId) {
            $user = User::with('affiliatedBusinesses')->findOrFail($userId);
            $affiliatedIds = $user->affiliatedBusinesses->pluck('busines_id')->toArray();
            $userAuthenticated = true;
        }

        /*
         * MODO LIGERO
         *
         * Este listado llevaba dentro el CATÁLOGO ENTERO de cada negocio. Con la
         * base de demostración eso son 111 productos en un negocio, 24 KB de
         * JSON, y la respuesta completa pasaba de 96 KB para pintar unas
         * tarjetas que solo enseñan nombre, logo, nota y tipo.
         *
         * El coste no es teórico: en el emulador Android la respuesta se cortaba
         * a media descarga —`unexpected end of stream`— y la pantalla de inicio
         * se quedaba sin negocios. En un teléfono con datos móviles es medio
         * megabyte por cada vez que alguien abre la app.
         *
         * Va como bandera y no por defecto a propósito: las versiones de la app
         * que ya están instaladas leen `products` de acá para pintar la ficha
         * del negocio, y quitárselo las dejaría con el catálogo vacío. Piden el
         * modo ligero las versiones que saben pedir el detalle aparte.
         */
        $ligero = $request->boolean('light');

        /*
         * DESDE DÓNDE MIRA QUIEN PREGUNTA.
         *
         * `index` ya lo hacía y este método no, y ES ESTE el que pinta la
         * pantalla de inicio: las tarjetas enseñaban la tarifa plana del panel
         * mientras el pedido se creaba con la de la distancia. A 12,5 km eso
         * era prometer $2.000 y cobrar $14.000.
         *
         * Opcional: sin coordenadas responde como siempre.
         */
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lon = $request->filled('lng') ? (float) $request->input('lng') : null;
        // El conjunto de la dirección elegida: en las tiendas de ese conjunto, el domicilio del conjunto.
        $conjunto = $request->filled('complex_id') ? (int) $request->input('complex_id') : null;

        $relaciones = ['owners', 'municipality'];
        $sinCatalogo = $ligero;

        if (! $ligero) {
            $relaciones[] = 'reviews';
        }

        if (! $sinCatalogo) {
            $relaciones = array_merge($relaciones, [
                'products.category', 'products.group',
                'products' => fn ($q) => $q->where('products.status', 1),
            ]);
        }

        // Ídem que en index(): un negocio desactivado no se publica.
        // Ver la nota de `index`: los productos retirados no salen del panel.
        $businesses = Business::with($relaciones)
            ->where('is_active', true)
            // Trae el horario resuelto en la consulta, para no preguntarlo una vez por tienda.
            ->conAbierto()
            ->orderByDesc('qualification')
            ->get();

        // Mapeamos los datos
        $formatted = $businesses->map(function ($business) use ($affiliatedIds, $userId, $ligero, $lat, $lon, $conjunto, $sinCatalogo) {
            $isAffiliated = in_array($business->busines_id, $affiliatedIds);

            $km = $this->distancias->kilometros(
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $lat,
                $lon,
            );

            return (new NegocioDelListadoResource(
                $business,
                reparto: [
                    'distance_km' => $km === null ? null : round($km, 2),
                    'delivery_fee' => $this->distancias->paraElPedido($km, $business->complex_id === null ? null : (int) $business->complex_id, $conjunto)['tarifa'],
                    'delivery_time_minutes' => $this->plazos->minutosPara($km),
                    'in_range' => $this->distancias->reparteHasta($km),
                ],
                /*
                 * OJO: NO ES LA MISMA FORMA DE PRODUCTO que el listado por
                 * cercania. Doce campos alli y siete aqui; la diferencia esta
                 * medida y escrita en la cabecera de
                 * `ProductoDestacadoResource`, y es un asunto de producto sin
                 * decidir. Pasarla por aqui la deja a la vista, en vez de
                 * enterrada en un `return` de cincuenta lineas.
                 */
                productos: $sinCatalogo
                    ? []
                    : ProductoDestacadoResource::deLaTienda($business, $isAffiliated, $userId),
                resenas: $ligero
                    ? []
                    : ResenaDelNegocioResource::collection($business->reviews)->resolve(),
                estaAfiliado: $isAffiliated,
                conDescripcion: true,
            ))->resolve();
        });

        // Igual que en `index`: las cerradas detrás, y entre ellas el orden por calificación.
        $formatted = $formatted->sortBy(fn ($n) => $n['accepting_orders'] ? 0 : 1)->values();

        return response()->json([
            'user_authenticated' => $userAuthenticated,
            'businesses' => $formatted,
        ]);
    }

    // Mostrar negocio con relaciones
    public function show(VerNegocioRequest $request)
    {

        /*
         * EL PRECIO SOLO LO VE QUIEN ESTÁ AFILIADO.
         *
         * El listado ya aplicaba esta regla —sin afiliación los productos salen
         * en 0 y la app los pinta con un candado— y acá no: se devolvía
         * `$product->pivot->price` tal cual. Bastaba con llamar a este endpoint
         * con el identificador del negocio para leer todos sus precios sin estar
         * afiliado a él, saltándose lo que la otra ruta protege.
         *
         * Sin `user_id` se responde como a un invitado: todo en 0.
         */
        // Un `user_id` ajeno no desbloquea precios: se responde como a un invitado.
        $userId = $this->cuentaDeQuienPregunta($request, $request->input('user_id'));

        $estaAfiliado = false;

        if ($userId) {
            $estaAfiliado = User::with('affiliatedBusinesses')
                ->findOrFail($userId)
                ->affiliatedBusinesses
                ->contains('busines_id', (int) $request->busines_id);
        }

        /*
         * Un negocio desactivado no se muestra ni entrando por su identificador.
         * El listado sí filtraba por `state`, pero acá se hacía un findOrFail
         * pelado: bastaba conservar el id —de un favorito, de un pedido viejo,
         * de un enlace— para seguir viendo la tienda y su catálogo como si nada.
         */
        $business = Business::where('is_active', true)->findOrFail($request->busines_id);

        /* El grupo y la tabla del oficio, de una vez: sin esto cada producto
           pediría los suyos por separado, y una droguería tiene miles. */
        $relacionDelOficio = ProductTypeSchema::relation((int) $business->type);
        $business->load(['owners', 'reviews', 'municipality']);

        $business->load(array_filter([
            'products.category',
            'products.group',
            $relacionDelOficio ? 'products.'.$relacionDelOficio : null,
            'products' => fn ($q) => $q->where('products.status', 1),
        ]));

        /*
         * LAS PROMOCIONES VIGENTES DE ESTA TIENDA.
         *
         * Sin esto, una promoción solo la veía quien hubiera abierto la
         * notificación: entrar a la tienda por el buscador o por favoritos no
         * enseñaba nada, y el producto en promoción se veía igual que los
         * demás. Media promoción, y encima la mitad que menos vende.
         *
         * Se manda DOS VECES a propósito: la lista entera para la franja de
         * arriba —«hoy en esta tienda»— y la etiqueta pegada a cada producto,
         * porque el catálogo se recorre producto a producto y volver a mirar
         * la lista desde la app sería repetir acá la regla de a qué alcanza
         * cada una.
         */
        $promociones = Promotion::conUsos()->with('products')
            ->where('business_id', $business->busines_id)
            ->where('status', Promotion::ENVIADA)
            ->get()
            ->filter(fn (Promotion $p) => $p->vigente());

        // Con las promociones apagadas por VeciPa'Ya la vitrina no anuncia ninguna.
        if (ModulosDeLaTienda::apagado((int) $business->busines_id, 'promociones')) {
            $promociones = collect();
        }

        $categorias = $promociones->contains(fn (Promotion $p) => $p->category_id !== null)
            ? Promotion::categoriasDelSurtido((int) $business->id)
            : [];

        /** La que rebaja más de las que alcanzan a este producto. */
        $promoDe = function (int $productoId) use ($promociones, $categorias) {
            $alcanzan = $promociones->filter(
                fn (Promotion $p) => $p->alcanza($productoId, $categorias[$productoId] ?? null),
            );

            if ($alcanzan->isEmpty()) {
                return null;
            }

            // Con varias, la que más rebaja sobre una unidad tipo. No es el
            // cálculo del carrito —ese lo hace `DescuentoPorPromocion` con las
            // cantidades reales—: acá solo se elige cuál anunciar.
            $mejor = $alcanzan->sortByDesc(
                // Sobre $100.000: con $1.000 el redondeo al 100 dejaba empatados un 10 % y un 14 %.
                fn (Promotion $p) => $p->descuentoSobre($p->minimoParaAplicar(), 100000),
            )->first();

            return (new PromocionDeLaFichaResource($mejor))->resolve();
        };

        $conInventario = app(VentaConInventario::class)->activa((int) $business->id);

        return response()->json([
            'business_id' => $business->busines_id,
            'name' => $business->name,
            'phone' => $business->phone,
            'address' => $business->address,
            'qualification' => (float) $business->qualification,
            'razon_social' => $business->razonSocial_DCD,
            'NIT' => $business->NIT,
            'logo' => $business->logo ?? 'https://example.com/default-logo.png',
            'type' => $business->type,
            'state' => (bool) $business->state,
            // Estado efectivo (pausa y horario), el mismo con el que el servidor acepta el pedido.
            'accepting_orders' => (bool) $business->recibiendo_ahora,
            // Para decir «Cerrado · abre mañana 7:00 a. m.»; nula si está abierta o no se sabe cuándo.
            'abre_de_nuevo' => $business->recibiendo_ahora ? null
                : app(HorarioDelNegocio::class)->proximaApertura($business)?->toIso8601String(),
            'motivo_cerrado' => $business->motivoCerrado(),
            // Con inventario la app marca «Agotado» y no deja pasar de lo que hay.
            'vende_con_inventario' => $conInventario,
            'municipality' => $business->municipality ? [
                'id' => $business->municipality->id,
                'name' => $business->municipality->name,
            ] : null,
            'owner_count' => $business->owners->count(),
            /*
             * DEL PROPIETARIO SOLO SALE LO QUE HACE FALTA PARA COMPRAR.
             *
             * Acá salían también su número de documento, su fecha de nacimiento, su
             * teléfono secundario y las notas internas que le haya puesto el
             * equipo. (Iba además un `document_type` que siempre valía null:
             * la columna real es `document_type_id`.) Nada de eso lo usa la
             * app —solo lee
             * `user_id`, para abrir el chat— y `indexByQualification` es un
             * endpoint PÚBLICO: cualquiera sin cuenta podía listar la cédula de
             * todos los tenderos aliados.
             *
             * Si algún día el panel necesita esos campos, van por la API de
             * administración, que ya exige rol 4 y módulo.
             */
            'owners' => PropietarioResource::collection($business->owners)->resolve(),
            'is_affiliated' => $estaAfiliado,
            /*
             * SIN PRECIO NO SE OFRECE.
             *
             * Copiar el surtido de otra tienda deja los productos en cero a
             * proposito: se copia QUE vende, no A CUANTO. Si esos cero
             * llegaran al comprador, la tienda estaria anunciando decenas de
             * productos que no puede despachar, y el que queda mal es el
             * domiciliario en la puerta.
             *
             * Se filtra por el precio GUARDADO y no por el que se muestra:
             * quien no esta afiliado sigue viendo el catalogo con candado,
             * como hasta ahora.
             */
            'products' => $business->products
                ->filter(fn ($p) => (float) ($p->pivot->price ?? 0) > 0)
                ->values()
                ->map(fn ($product) => (new ProductoDeLaFichaResource(
                    $product, $estaAfiliado, $promoDe, (int) $business->type, $conInventario,
                ))->resolve()),

            /*
                 * Las promociones de la tienda, para la franja de arriba. Solo las
                 * que DESCUENTAN: una que solo avisa —«traemos pan a las 4»— ya
                 * llegó por la campana y anunciarla otra vez en la ficha sería
                 * ruido sobre algo que no cambia ningún precio.
                 */
            'promociones' => $promociones
                ->filter(fn (Promotion $p) => $p->descuenta())
                ->map(fn (Promotion $p) => (new PromocionDeLaFichaResource($p))->resolve())
                ->values(),
            'reviews' => ResenaDelNegocioResource::collection($business->reviews)->resolve(),
        ]);
    }
}
