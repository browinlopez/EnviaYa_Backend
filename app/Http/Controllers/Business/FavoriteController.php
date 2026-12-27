<?php

declare(strict_types=1);

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\AlternarFavoritoRequest;
use App\Http\Requests\Business\MisFavoritosRequest;
use App\Http\Resources\Negocio\NegocioFavoritoResource;
use App\Http\Resources\Negocio\ResenaDelNegocioResource;
use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Models\Business\BusinessUserFavorite;
use App\Models\User;
use App\Services\TarifaPorDistancia;

class FavoriteController extends Controller
{
    use ComprobarPertenencia;

    // La forma de cada pieza vive en su Resource: propietario, producto y reseña.
    public function __construct(
        private readonly TarifaPorDistancia $distancias,
    ) {}

    public function toggleFavorite(AlternarFavoritoRequest $request)
    {
        // El id viene en el cuerpo: sin esto cualquiera marcaba favoritos a nombre de otro.
        if ($ajena = $this->negarCuentaAjena($request, $request->user_id)) {
            return $ajena;
        }

        $userId = $request->user_id;
        $businessId = $request->busines_id;

        $favorite = BusinessUserFavorite::where('user_id', $userId)
            ->where('business_id', $businessId)
            ->first();

        if ($favorite) {
            // ya existe, eliminarlo
            $favorite->delete();

            return response()->json(['message' => 'Eliminado de favoritos']);
        } else {
            // no existe, crearlo
            BusinessUserFavorite::create([
                'user_id' => $userId,
                'busines_id' => $businessId,
            ]);

            return response()->json(['message' => 'Agregado a favoritos']);
        }
    }

    // Listar favoritos del usuario
    public function myFavorites(MisFavoritosRequest $request)
    {
        // Los favoritos de otra cuenta no se listan aunque se mande su id.
        if ($ajena = $this->negarCuentaAjena($request, $request->user_id)) {
            return $ajena;
        }

        $userId = $request->user_id;

        /*
         * Desde dónde mira quien pregunta, igual que los otros dos listados.
         *
         * Sin esto los favoritos eran el único sitio donde la tarifa salía
         * plana y donde no se sabía si la tienda reparte hasta la dirección
         * elegida. Opcional: sin coordenadas responde como antes.
         */
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lon = $request->filled('lng') ? (float) $request->input('lng') : null;
        // El conjunto de la dirección elegida: en las tiendas de ese conjunto, el domicilio del conjunto.
        $conjunto = $request->filled('complex_id') ? (int) $request->input('complex_id') : null;

        /*
         * Favoritos de negocios ACTIVOS, y con sus productos activos.
         *
         * Esta era la puerta de atrás: el listado del catálogo sí filtraba por
         * `state`, pero acá no, así que desactivar una tienda desde el panel la
         * sacaba del inicio y la dejaba intacta en la pestaña de favoritos de
         * quien ya la tenía guardada — con su catálogo, sus precios y el botón
         * de pedir.
         */
        /*
         * MODO LIGERO, igual que en el listado del inicio.
         *
         * Esta pantalla pinta TARJETAS de tienda —logo, nombre, nota, tarifa—
         * y no enseña ni un producto. Aun asi la respuesta traia el catalogo
         * entero de cada favorito: medido con la base de demostracion, 38 KB
         * para UN solo favorito, de los cuales 36 eran 185 productos que nadie
         * mira. Con cinco favoritos son casi 200 KB cada vez que se abre la
         * pestaña.
         *
         * Y no es solo gasto de datos: la peticion mas pesada es la que se
         * corta a medias en una red lenta, que es como el listado del inicio
         * acababa fallando en el emulador.
         *
         * Va OPCIONAL, como en el otro: las versiones de la app ya instaladas
         * no mandan la bandera y siguen recibiendo lo de siempre.
         */
        $ligero = $request->boolean('light');
        // El surtido es del catálogo, que aún no está en la V3: hasta entonces viaja vacío.
        $sinCatalogo = $ligero;

        $favorites = BusinessUserFavorite::where('user_id', $userId)
            ->whereHas('business', fn ($q) => $q->where('is_active', true))
            ->with(array_filter([
                // Horario resuelto en la consulta: sin esto serían dos consultas por favorito.
                'business' => fn ($q) => $q->conAbierto(),
                'business.owners',
                'business.municipality',
                // Ni siquiera se traen de la base si no van a viajar.
                $ligero ? null : 'business.reviews',
            ]) + ($sinCatalogo ? [] : [
                'business.products' => fn ($q) => $q->where('products.status', 1),
            ]))
            ->get();

        // La misma regla del catálogo: el precio solo lo ve el afiliado a esa tienda.
        $afiliadas = User::with('affiliatedBusinesses')->findOrFail($userId)
            ->affiliatedBusinesses->pluck('busines_id')->all();

        $formatted = $favorites->map(function ($favorite) use ($lat, $lon, $conjunto, $ligero, $sinCatalogo, $afiliadas, $userId) {
            $business = $favorite->business;

            $km = $this->distancias->kilometros(
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $lat,
                $lon,
            );

            return (new NegocioFavoritoResource(
                $business,
                favoritoId: (int) $favorite->id,
                reparto: [
                    'distance_km' => $km === null ? null : round($km, 2),
                    'delivery_fee' => $this->distancias->paraElPedido($km, $business->complex_id === null ? null : (int) $business->complex_id, $conjunto)['tarifa'],
                    'in_range' => $this->distancias->reparteHasta($km),
                ],
                productos: $sinCatalogo
                    ? []
                    : ProductoDelNegocioResource::deLaTienda(
                        $business, in_array($business->busines_id, $afiliadas), $userId,
                    ),
                resenas: $ligero
                    ? []
                    : ResenaDelNegocioResource::collection($business->reviews)->resolve(),
            ))->resolve();
        });

        // Las abiertas primero, como en el inicio: lo que se puede pedir ya queda arriba.
        $formatted = $formatted->sortBy(fn ($n) => $n['accepting_orders'] ? 0 : 1)->values();

        return response()->json([
            'favorites' => $formatted,
        ]);
    }
}
