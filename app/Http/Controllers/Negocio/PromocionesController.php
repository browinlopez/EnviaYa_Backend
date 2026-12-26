<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\GuardarPromocionRequest;
use App\Http\Resources\Promocion\PromocionResource;
use App\Models\Business;
use App\Models\Product\ProductBusiness;
use App\Models\Promotion;
use App\Services\PromocionesDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LAS PROMOCIONES QUE ESCRIBE EL TENDERO
 *
 * Dos rutas y nada más: ver las que ha mandado y mandar una. No hay editar ni
 * borrar a propósito — una promoción enviada ya está en el teléfono de sus
 * clientes, y un botón de «borrar» que no la quita de ahí es una mentira en la
 * pantalla. Lo que se puede hacer con una promoción equivocada es mandar otra,
 * igual que en la vida real.
 *
 * El negocio NO viene en el cuerpo: lo pone el middleware `negocio` a partir de
 * quién pide. Es lo que impide que alguien mande una promoción en nombre de la
 * tienda de al lado, con el nombre de esa tienda en la barra de notificaciones
 * de sus clientes.
 */
class PromocionesController extends Controller
{
    public function __construct(private PromocionesDeLaTienda $promociones) {}

    /**
     * Su historial, y de paso lo que necesita la pantalla para abrirse.
     *
     * `le_quedan_hoy` y `destinatarios` van acá y no en un endpoint aparte
     * porque la pantalla los necesita ANTES de que escriba nada: el botón dice
     * «Enviar a mis 34 clientes» desde el primer momento, y si ya gastó el cupo
     * del día conviene decírselo antes de que redacte, no después.
     */
    public function index(Request $request)
    {
        $businessId = (int) $request->attributes->get('busines_id');

        /*
         * Las retiradas NO salen en la lista.
         *
         * La fila sigue ahí —el tope diario la cuenta—, pero enseñarla sería
         * confuso: el tendero la retiró justamente para que desapareciera, y
         * verla en su historial parecería que no funcionó.
         */
        $promociones = Promotion::conUsos()->with(['products', 'categoria'])
            ->where('business_id', $businessId)
            ->where('status', '!=', Promotion::RETIRADA)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $this->conSusPrecios($promociones, $businessId);

        $lista = $promociones
            ->map(fn (Promotion $p) => (new PromocionResource($p))->resolve());

        return response()->json([
            'promociones' => $lista,
            'destinatarios' => count($this->promociones->destinatarios($businessId)),
            'le_quedan_hoy' => $this->promociones->leQuedanHoy($businessId),
            'maximo_letras' => PromocionesDeLaTienda::MAXIMO_CARACTERES,
        ]);
    }

    /** Las reglas del texto, la vigencia, el tope y los productos. Iguales al crear y al corregir. */
    /** La regla tal como se guarda, a partir de lo que mandó la pantalla. */
    private function regla(Request $request): array
    {
        return [...$this->reglaDeDescuento($request), ...$this->tope($request), ...$this->categoria($request)];
    }

    // Solo si la pantalla la mandó: la app publicada no la conoce y al corregir no debe borrarla.
    private function categoria(Request $request): array
    {
        if (! $request->has('categoria_id')) {
            return [];
        }

        $categoria = $request->input('categoria_id');

        return ['category_id' => $categoria === null || $categoria === '' ? null : (int) $categoria];
    }

    // La categoría tiene que tener algo a la venta en esta tienda: si no, la promoción no rebaja nada.
    private function categoriaSuya(int $businessId, Request $request): bool
    {
        $categoria = $this->categoria($request)['category_id'] ?? null;

        return $categoria === null || DB::table('business_products as bp')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->where('bp.business_id', $businessId)
            ->where('bp.is_active', true)
            ->whereRaw('COALESCE(bp.category_id, p.category_id) = ?', [$categoria])
            ->exists();
    }

    // Con categoría, la promoción vale para toda ella: los productos escogidos sobran.
    /** @return list<int> */
    private function productosDe(Request $request): array
    {
        return ($this->categoria($request)['category_id'] ?? null) !== null
            ? []
            : array_map('intval', $request->input('productos', []));
    }

    /**
     * El tope de usos, SOLO si la pantalla lo mandó.
     *
     * Se mira `has()` y no el valor: la app publicada en las tiendas no sabe
     * que este campo existe, así que al corregir una promoción no manda nada.
     * Si se incluyera siempre, esa corrección le borraría en silencio el tope
     * a una promoción creada desde la pantalla nueva.
     */
    private function tope(Request $request): array
    {
        if (! $request->has('max_usos')) {
            return [];
        }

        $tope = $request->input('max_usos');

        return ['max_usos' => $tope === null || $tope === '' ? null : (int) $tope];
    }

    /**
     * LAS FECHAS TIENEN QUE TENER SENTIDO JUNTAS.
     *
     * Cada una por separado podía ser válida y el par no: «empieza el 30 de
     * noviembre» con «solo hoy» guardaba una promoción que vencía antes de
     * empezar, y que ningún cliente podía usar nunca. Se revisa con las fechas
     * YA RESUELTAS —un plazo como «fin de semana» se vuelve fecha acá—, que es
     * lo único que se puede comparar.
     */
    private function fechasIncoherentes(Request $request): ?JsonResponse
    {
        $ventana = $this->ventana($request);
        if ($ventana === []) {
            return null;
        }

        [$desde, $hasta] = $ventana;
        if ($hasta === null) {
            return null;
        }

        if ($hasta->lt(now())) {
            return response()->json([
                'message' => 'Esa fecha de fin ya pasó: la promoción nacería vencida.',
                'errors' => ['hasta' => ['Esa fecha de fin ya pasó: la promoción nacería vencida.']],
            ], 422);
        }

        if ($desde !== null && $hasta->lt($desde)) {
            $texto = 'La promoción termina antes de empezar. Elige una fecha de fin igual o posterior al '
                .$desde->locale('es')->translatedFormat('j \d\e F').'.';

            return response()->json([
                'message' => $texto,
                'errors' => ['desde' => [$texto]],
            ], 422);
        }

        return null;
    }

    /**
     * Desde cuándo y hasta cuándo, a partir de lo que mandó la pantalla.
     *
     * Devolver `[]` cuando no viene ninguna de las dos no es un descuido: para
     * `corregir` significa «no toques las fechas», y es lo que arregla que
     * corregir el texto de una promoción le borrara el vencimiento.
     */
    private function ventana(Request $request): array
    {
        $hasta = $request->input('hasta');
        $desde = $request->input('desde');

        if ($hasta === null && $desde === null) {
            return [];
        }

        $esPlazo = in_array($hasta, PromocionesDeLaTienda::PLAZOS, true);

        return $this->promociones->ventana(
            $esPlazo ? $hasta : null,
            $desde,
            $esPlazo ? null : $hasta,
        );
    }

    private function reglaDeDescuento(Request $request): array
    {
        $tipo = $request->input('tipo', Promotion::SIN_DESCUENTO);

        if ($tipo === Promotion::PORCENTAJE) {
            return [
                'tipo' => $tipo,
                // Se guarda como fracción (0.20) y no como 20: es lo que
                // esperaba la columna desde 2025 y lo que multiplica directo.
                'percentage_discount' => ((int) $request->input('porcentaje')) / 100,
                'lleva' => null,
                'paga' => null,
            ];
        }

        if ($tipo === Promotion::NXM) {
            return [
                'tipo' => $tipo,
                'percentage_discount' => null,
                'lleva' => (int) $request->input('lleva'),
                'paga' => (int) $request->input('paga'),
            ];
        }

        return [
            'tipo' => Promotion::SIN_DESCUENTO,
            'percentage_discount' => null,
            'lleva' => null,
            'paga' => null,
        ];
    }

    /**
     * Que los productos sean DE SU TIENDA.
     *
     * `exists:products` solo comprueba que existan en el catálogo maestro, que
     * es de toda la plataforma. Sin esto, un tendero podría anunciar algo que
     * no vende: sus clientes tocarían el aviso y no llegarían a ninguna parte.
     *
     * @param  list<int>  $productos
     */
    private function sonSuyos(int $businessId, array $productos): bool
    {
        if ($productos === []) {
            return true;
        }

        // Una oferta retirada (`is_active` falso) ya no es suya: en MySQL se borraba la fila.
        $suyos = DB::table('business_products')
            ->where('business_id', $businessId)
            ->whereIn('product_id', $productos)
            ->where('is_active', true)
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_diff($productos, $suyos) === [];
    }

    /** Escribirla y mandarla. Es la misma acción: no hay borradores. */
    public function store(GuardarPromocionRequest $request)
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $negocio = $request->attributes->get('negocio');

        if ($malas = $this->fechasIncoherentes($request)) {
            return $malas;
        }

        if (! $this->promociones->puedeEnviar($businessId)) {
            return response()->json([
                'message' => 'Ya enviaste tus promociones de hoy. Puedes mandar otra mañana.',
                'reason' => 'limite_diario',
            ], 422);
        }

        $productos = $this->productosDe($request);

        if (! $this->sonSuyos($businessId, $productos)) {
            return response()->json([
                'message' => 'Alguno de esos productos no es de tu negocio.',
                'reason' => 'producto_ajeno',
            ], 422);
        }

        if (! $this->categoriaSuya($businessId, $request)) {
            return response()->json([
                'message' => 'No tienes productos a la venta en esa categoría.',
                'reason' => 'categoria_ajena',
            ], 422);
        }

        $destinatarios = $this->promociones->destinatarios($businessId);

        if (count($destinatarios) > PromocionesDeLaTienda::MAXIMO_DESTINATARIOS) {
            // Ver la cabecera del servicio: pasado este tamaño el envío directo
            // agota el tiempo de espera y hay que moverlo a la cola.
            return response()->json([
                'message' => 'Tu negocio tiene demasiados clientes para enviar desde acá. Escríbenos y lo hacemos por ti.',
                'reason' => 'demasiados_destinatarios',
            ], 422);
        }

        $negocio = $negocio instanceof Business
            ? $negocio
            : Business::findOrFail($businessId);

        $promocion = $this->promociones->publicar(
            $negocio,
            $request->string('texto')->toString(),
            $productos,
            (int) $request->user()->user_id,
            $this->ventana($request),
            $this->regla($request),
        );

        return response()->json([
            'message' => count($destinatarios) === 0
                // Se dice claro en vez de cantar «enviada» sobre cero personas:
                // el tendero creería que su promoción salió y no entendería por
                // qué no vende más.
                ? 'Guardamos tu promoción, pero todavía no tienes clientes afiliados que la reciban.'
                : 'Tu promoción salió a '.count($destinatarios).' cliente'.(count($destinatarios) === 1 ? '' : 's').'.',
            'promocion' => new PromocionResource($promocion),
            'le_quedan_hoy' => $this->promociones->leQuedanHoy($businessId),
        ], 201);
    }

    /**
     * EL PRECIO QUE LE PONE ESTA TIENDA A CADA PRODUCTO.
     *
     * `products` trae el nombre y la foto del catálogo maestro; el precio no
     * está ahí, está en `products_business`, porque cada tienda pone el suyo.
     *
     * Sin él, la pantalla de Promociones no puede simular nada al CORREGIR una
     * promoción ya enviada: la caja de arriba decía «Sobre qué productos: 2
     * productos» y el recuadro de debajo, «Elige un producto». Al crearla sí
     * salía, porque ahí los productos venían del surtido, con su precio.
     *
     * Y la simulación no es un adorno: es lo único que dice cuánto cuesta la
     * promoción. «Lleva 3 paga 2» suena inofensivo hasta que uno ve que sobre
     * algo de $12.500 son $12.500 que deja de ingresar cada tres ventas.
     *
     * UNA consulta para todas las promociones de la lista, no una por
     * promoción: con cincuenta en el historial eso serían cincuenta viajes.
     *
     * @param  Collection<int, Promotion>  $promociones
     */
    private function conSusPrecios($promociones, int $businessId): void
    {
        $ids = $promociones
            ->flatMap(fn (Promotion $p) => $p->products->pluck('products_id'))
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        // Por el modelo: la libra se guarda por gramo y el accesor la devuelve como la ve el dueño.
        $precios = ProductBusiness::where('business_id', $businessId)
            ->whereIn('product_id', $ids)
            ->where('is_active', true)
            ->get()
            ->mapWithKeys(fn (ProductBusiness $o) => [(int) $o->product_id => $o->price]);

        foreach ($promociones as $promocion) {
            foreach ($promocion->products as $producto) {
                /* El que ya no esté en el surtido se queda sin precio y la
                   pantalla no simula nada con él, que es lo correcto: lo
                   quitaron de la tienda. */
                $producto->setAttribute('precio_en_la_tienda', $precios[$producto->products_id] ?? null);
            }
        }
    }

    /**
     * La promoción de ESTA tienda, o 404.
     *
     * Un 404 y no un 403 a propósito: responder «prohibido» sobre el número de
     * otra tienda confirmaría que esa promoción existe, y probando números se
     * podría averiguar cuántas manda el vecino.
     */
    private function suya(Request $request, int $id): ?Promotion
    {
        $businessId = (int) $request->attributes->get('busines_id');

        $promocion = Promotion::conUsos()->with(['products', 'categoria'])
            ->where('business_id', $businessId)
            ->whereKey($id)
            ->first();

        if ($promocion) {
            $this->conSusPrecios(collect([$promocion]), $businessId);
        }

        return $promocion;
    }

    /**
     * Corregirla.
     *
     * Arregla el aviso en la campana de cada cliente. NO vuelve a sonar el
     * teléfono: el zumbido ya salió, y hacerlo sonar otra vez por la misma
     * promoción molesta más que el error de dedo que se venía a corregir.
     */
    public function update(GuardarPromocionRequest $request, int $id)
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $promocion = $this->suya($request, $id);

        if (! $promocion) {
            return response()->json(['message' => 'Esa promoción no es de tu negocio.'], 404);
        }

        if ((int) $promocion->state === Promotion::RETIRADA) {
            return response()->json([
                'message' => 'Esa promoción ya la retiraste. Escribe una nueva.',
                'reason' => 'ya_retirada',
            ], 422);
        }

        if ($malas = $this->fechasIncoherentes($request)) {
            return $malas;
        }

        $productos = $this->productosDe($request);

        if (! $this->sonSuyos($businessId, $productos)) {
            return response()->json([
                'message' => 'Alguno de esos productos no es de tu negocio.',
                'reason' => 'producto_ajeno',
            ], 422);
        }

        if (! $this->categoriaSuya($businessId, $request)) {
            return response()->json([
                'message' => 'No tienes productos a la venta en esa categoría.',
                'reason' => 'categoria_ajena',
            ], 422);
        }

        $corregida = $this->promociones->corregir(
            $promocion,
            $request->string('texto')->toString(),
            $productos,
            $this->ventana($request),
            $this->regla($request),
        );

        return response()->json([
            'message' => 'Corregimos tu promoción. A quien ya la recibió le aparecerá el texto nuevo.',
            'promocion' => new PromocionResource($corregida),
        ]);
    }

    /**
     * Retirarla.
     *
     * Le quita el aviso de la campana a todos. No devuelve el cupo del día: ese
     * ya se gastó cuando los teléfonos sonaron, y devolverlo dejaría mandar y
     * retirar en bucle hasta hartar a los clientes.
     */
    public function destroy(Request $request, int $id)
    {
        $promocion = $this->suya($request, $id);

        if (! $promocion) {
            return response()->json(['message' => 'Esa promoción no es de tu negocio.'], 404);
        }

        $this->promociones->retirar($promocion);

        return response()->json([
            'message' => 'La retiramos. Ya no le aparece a tus clientes.',
        ]);
    }
}
