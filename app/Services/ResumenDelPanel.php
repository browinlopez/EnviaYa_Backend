<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Area;
use App\Models\Marketing\Banner;
use App\Models\Operacion\DomiciliaryDocument;
use App\Models\Operacion\SafetyIncident;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use App\Queries\PedidosDelPanel;
use App\Support\FiltroDeFechas;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * El tablero de inicio del panel: la serie del periodo, los mejores negocios y los bloques que cada area ve segun sus modulos. Eran 380 de las 497 lineas de AdminApiController, cuyo unico trabajo era responder /admin/overview.
 */
class ResumenDelPanel
{
    /**
     * Los conteos que esta pantalla pide DOS VECES, contados una.
     *
     * No es un invento: medido con la sonda de consultas, `/admin/overview`
     * hacia 48 consultas y cuatro salian repetidas. Tres eran el mismo
     * agregado preguntado por dos partes de la misma pantalla —el bloque de
     * cifras generales de arriba y los bloques por area de abajo—:
     *
     *   select count(*) from `business`     x2
     *   select count(*) from `products`     x2
     *   los pedidos activos sin pago aprobado        x2
     *
     * Y daban el MISMO numero, comprobado contra la respuesta real: 7, 586 y
     * 22. O sea que no eran dos preguntas parecidas, eran la misma pregunta
     * cobrada dos veces.
     *
     * POR QUE UN CAMPO DE LA INSTANCIA Y NO UNA CACHE. Porque la vida de esta
     * memoria tiene que ser exactamente la de la peticion, y eso es lo que
     * dura la instancia: el contenedor crea una por cada `ResumenDelPanel`
     * que inyecta y no la comparte. Una `Cache::remember` de treinta segundos
     * haria que el panel enseñara un conteo viejo —el sintoma seria «cree un
     * negocio y el tablero sigue diciendo 7»— y habria que decidir cuanto
     * vive y quien lo invalida. Aqui no hay nada que invalidar.
     *
     * Eso de que el contenedor no la comparte es la condicion que lo hace
     * seguro, asi que **esta fijado por una prueba**: si alguien la registrara
     * como `singleton` —o Octane la mantuviera viva—, estos numeros se
     * quedarian congelados entre peticiones distintas y nadie lo notaria.
     *
     * @var array<string, int>
     */
    private array $yaContado = [];

    /** @param  callable(): int  $contar */
    private function unaVez(string $llave, callable $contar): int
    {
        return $this->yaContado[$llave] ??= $contar();
    }

    /** Cuantas tiendas hay dadas de alta, contando las ocultas. */
    public function negociosEnTotal(): int
    {
        return $this->unaVez('business', fn () => DB::table('businesses')->count());
    }

    /** Cuantas referencias hay en el catalogo general. */
    public function productosEnTotal(): int
    {
        return $this->unaVez('products', fn () => DB::table('products')->count());
    }

    /**
     * Pedidos vivos que todavia no tienen un pago aprobado.
     *
     * Se resuelve contra `payments`, que es el registro real del dinero
     * recibido, y no contra `orderssales.payment_state`, que es una copia
     * denormalizada que puede quedar desincronizada. Usar la bandera hacia
     * que el panel contara como pendientes pedidos que la pantalla de Pagos
     * mostraba aprobados: dos pantallas, dos respuestas.
     *
     * Sale en el tablero como `pending_payment` y en el bloque de
     * Contabilidad como `unpaid_orders`. Son dos nombres de la misma cifra y
     * los dos se quedan —la respuesta no cambia—, pero la consulta es una.
     */
    public function pedidosSinPagoAprobado(): int
    {
        return $this->unaVez('sin_pago', fn () => PedidosComoAntes::tabla()
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            ->whereNotExists(fn ($q) => (new PedidosDelPanel)->pagoAprobado($q))
            ->count());
    }

    /** Serie por día con el periodo anterior alineado al mismo índice. */
    public function serieDiaria($entregadas, Carbon $desde, int $dias): array
    {
        $porDia = $entregadas->groupBy(fn ($o) => Carbon::parse($o->sale_date)->toDateString());
        $serie = [];

        for ($i = 0; $i < $dias; $i++) {
            $dia = (clone $desde)->addDays($i);
            $diaPrevio = (clone $dia)->subDays($dias);

            $serie[] = [
                'date' => $dia->toDateString(),
                'label' => $dia->format('d M'),
                'revenue' => round(($porDia[$dia->toDateString()] ?? collect())->sum('total'), 2),
                'revenue_prev' => round(($porDia[$diaPrevio->toDateString()] ?? collect())->sum('total'), 2),
                'orders' => ($porDia[$dia->toDateString()] ?? collect())->count(),
            ];
        }

        return $serie;
    }

    public function topNegocios(Carbon $desde)
    {
        return DB::table('businesses as b')
            ->leftJoinSub(PedidosComoAntes::consulta(), 'o', function ($j) use ($desde) {
                $j->on('o.busines_id', '=', 'b.id')
                    ->where('o.state', '=', OrdersSales::ENTREGADO)
                    ->where('o.sale_date', '>=', $desde);
            })
            ->groupBy('b.id', 'b.name', 'b.logo', 'b.qualification')
            ->orderByDesc(DB::raw('COALESCE(SUM(o.total), 0)'))
            ->limit(8)
            ->get([
                'b.id as busines_id',
                'b.name',
                'b.logo',
                'b.qualification',
                DB::raw('COUNT(o."orderSales_id") as orders'),
                DB::raw('COALESCE(SUM(o.total), 0) as revenue'),
            ]);
    }

    /* ==================================================================
       USUARIOS
       ================================================================== */

    /** Permisos ya recortados por el nivel de quien pregunta. */
    // El tablero general recorta datos personales con esto: basta con ver uno de los módulos.
    public function veAlguno(Request $request, string ...$modulos): bool
    {
        $matriz = $this->permisosDe($request)['matriz'];

        return collect($modulos)->contains(fn (string $m) => ($matriz[$m]['view'] ?? false) === true);
    }

    private function permisosDe(Request $request): array
    {
        $user = $request->user();
        // La relacion y no `Area::find`: el middleware `modulo` ya la resolvio
        // en esta misma instancia de usuario, asi que aqui no cuesta una
        // consulta. Ver `User::area()`.
        $area = $user?->area;

        if (! $area || (int) $area->state !== 1) {
            return ['area' => null, 'matriz' => []];
        }

        return [
            'area' => $area,
            'matriz' => $area->permisos($user->access_level ?? Area::NIVEL_GESTOR),
        ];
    }

    /**
     * Lo que le toca a cada área en el panel de inicio, en su orden.
     *
     * Es lo único de todo esto que sabe de áreas, y a propósito: es una
     * preferencia de presentación, no una regla de seguridad. Un área que no
     * esté acá cae al orden general, que empieza por la operación.
     */
    private const ORDEN_POR_AREA = [
        'gerencia' => ['dinero', 'comercial', 'operacion', 'marketing', 'calidad', 'sst', 'contabilidad'],
        'contabilidad' => ['contabilidad', 'dinero', 'operacion'],
        'marketing' => ['marketing', 'dinero', 'comercial'],
        'comercial' => ['comercial', 'dinero', 'operacion', 'calidad'],
        'sst' => ['sst', 'operacion'],
        'calidad' => ['calidad', 'operacion', 'comercial'],
        'operaciones' => ['operacion', 'calidad', 'comercial'],
    ];

    private const ORDEN_POR_DEFECTO = [
        'dinero', 'operacion', 'contabilidad', 'comercial', 'marketing', 'sst', 'calidad',
    ];

    /**
     * Bloques del inicio para quien pregunta.
     *
     * Cada bloque se calcula SOLO si su permiso lo autoriza: los que no
     * corresponden ni se consultan, así que un auxiliar de SST no paga el
     * costo de agregar el reporte financiero que después no vería.
     */
    public function bloquesDelInicio(Request $request): array
    {
        ['area' => $area, 'matriz' => $matriz] = $this->permisosDe($request);

        $ve = fn (string ...$modulos) => (bool) array_filter(
            $modulos,
            fn ($m) => ($matriz[$m]['view'] ?? false) === true,
        );

        $bloques = [];

        if ($ve('liquidaciones', 'pagos')) {
            $bloques['contabilidad'] = $this->bloqueContabilidad($ve('liquidaciones'), $ve('pagos'));
        }

        if ($ve('sst.documentos', 'sst.incidentes')) {
            $bloques['sst'] = $this->bloqueSst();
        }

        if ($ve('pqrs', 'resenas')) {
            $bloques['calidad'] = $this->bloqueCalidad($ve('pqrs'), $ve('resenas'));
        }

        if ($ve('marketing', 'marketing.banners', 'marketing.cupones')) {
            $bloques['marketing'] = $this->bloqueMarketing();
        }

        if ($ve('negocios', 'productos', 'conjuntos')) {
            $bloques['comercial'] = $this->bloqueComercial($ve('negocios'), $ve('productos'), $ve('conjuntos'));
        }

        return [
            'focus' => $area?->code,
            'order' => self::ORDEN_POR_AREA[$area?->code] ?? self::ORDEN_POR_DEFECTO,
            'blocks' => $bloques,
        ];
    }

    /* -------------------------- CONTABILIDAD --------------------------- */

    private function bloqueContabilidad(bool $veLiquidaciones, bool $vePagos): array
    {
        $datos = [];

        if ($veLiquidaciones) {
            // El corte se aprueba y se gira aparte (ADR-009 §2): lo pagado sale de `payouts`.
            $c = DB::table('v_settlement_payouts')
                ->selectRaw("COUNT(*) FILTER (WHERE status = 'draft') as borradores")
                ->selectRaw("COUNT(*) FILTER (WHERE status = 'approved' AND outstanding > 0) as por_pagar")
                ->selectRaw("COALESCE(SUM(outstanding) FILTER (WHERE status = 'approved' AND outstanding > 0), 0) as debe")
                ->selectRaw("COALESCE(SUM(net_payable) FILTER (WHERE status = 'approved' AND net_payable > 0"
                    .' AND outstanding <= 0), 0) as pagado')
                ->first();

            $datos += [
                'settlements_draft' => (int) ($c->borradores ?? 0),
                'settlements_approved' => (int) ($c->por_pagar ?? 0),
                'payable' => round((float) ($c->debe ?? 0), 2),
                'paid_amount' => round((float) ($c->pagado ?? 0), 2),
            ];
        }

        if ($vePagos) {
            $datos += [
                // Un pago fallido no tiene `paid_at`: su fecha es la del intento.
                'payments_rejected' => DB::table('payments')
                    ->where('status', 'failed')
                    ->where('created_at', '>=', Carbon::now()->subDays(30))
                    ->count(),
                // La misma cifra que `pending_payment` del tablero, contada
                // una sola vez. Ver `pedidosSinPagoAprobado()`.
                'unpaid_orders' => $this->pedidosSinPagoAprobado(),
            ];
        }

        return $datos;
    }

    /* ------------------------------- SST ------------------------------- */

    private function bloqueSst(): array
    {
        $hoy = Carbon::today()->toDateString();
        $aviso = Carbon::today()->addDays(DomiciliaryDocument::AVISO_DIAS)->toDateString();

        $activos = DB::table('couriers')->where('status', 1)->count();
        $obligatorios = DomiciliaryDocument::enV3(DomiciliaryDocument::OBLIGATORIOS);

        // Le faltan papeles a quien no tiene vigentes los cinco obligatorios.
        $completos = DB::table('courier_documents')
            ->where('status', 1)
            ->whereIn('type', $obligatorios)
            ->tap(fn ($q) => FiltroDeFechas::desde($q, 'expiration_date', $hoy))
            ->groupBy('courier_id')
            ->havingRaw('COUNT(DISTINCT type) = ?', [count($obligatorios)])
            ->pluck('courier_id')
            ->count();

        return [
            'expired' => DB::table('courier_documents')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::antesDe($q, 'expiration_date', $hoy))
                ->count(),
            'expiring' => DB::table('courier_documents')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'expiration_date', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta($q, 'expiration_date', $aviso))
                ->count(),
            'couriers_active' => $activos,
            'couriers_incomplete' => max(0, $activos - $completos),
            'without_contract' => DB::table('couriers')
                ->where('status', 1)->whereNull('contract_signed_at')->count(),
            'incidents_open' => DB::table('safety_incidents')
                ->whereIn('status', [0, 1])->count(),
            'incidents_serious' => DB::table('safety_incidents')
                ->whereIn('status', [0, 1])->where('severity', SafetyIncident::GRAVEDADES_V3['grave'])->count(),
            'days_off' => (int) DB::table('safety_incidents')
                ->where('occurred_at', '>=', Carbon::now()->subDays(90))
                ->sum('days_off'),
        ];
    }

    /* ----------------------------- CALIDAD ----------------------------- */

    private function bloqueCalidad(bool $vePqrs, bool $veResenas): array
    {
        $datos = [];

        if ($vePqrs) {
            $abiertas = DB::table('support_requests')->whereIn('status', [0, 1]);

            $datos += [
                'pqrs_open' => (clone $abiertas)->count(),
                'pqrs_unassigned' => (clone $abiertas)->whereNull('assigned_to')->count(),
                // Fuera de plazo: es la única cifra de esta pantalla que
                // significa que alguien está esperando de más ahora mismo.
                'pqrs_overdue' => (clone $abiertas)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', Carbon::now())
                    ->count(),
                'pqrs_resolved_30d' => DB::table('support_requests')
                    ->whereIn('status', [2, 3])
                    ->where('resolved_at', '>=', Carbon::now()->subDays(30))
                    ->count(),
            ];
        }

        if ($veResenas) {
            $desde = Carbon::now()->subDays(30);

            $negocios = DB::table('business_reviews')
                ->where('created_at', '>=', $desde)->where('qualification', '<=', 2)->count();
            $repartidores = DB::table('courier_reviews')
                ->where('created_at', '>=', $desde)->where('qualification', '<=', 2)->count();

            $datos['negative_reviews_30d'] = $negocios + $repartidores;
        }

        return $datos;
    }

    /* ---------------------------- MARKETING ---------------------------- */

    private function bloqueMarketing(): array
    {
        $hoy = Carbon::today()->toDateString();
        $desde = Carbon::today()->subDays(29)->toDateString();

        $eventos = DB::table('banner_events')
            ->where('event_date', '>=', $desde)
            ->selectRaw("SUM(CASE WHEN type = 'impression' THEN 1 ELSE 0 END) as impresiones")
            ->selectRaw("SUM(CASE WHEN type = 'click' THEN 1 ELSE 0 END) as clics")
            ->first();

        $impresiones = (int) ($eventos->impresiones ?? 0);
        $clics = (int) ($eventos->clics ?? 0);

        return [
            // «Vivo hoy» es empezo hoy o antes Y termina hoy o despues. Como
            // rangos: ver `FiltroDeFechas`.
            'campaigns_live' => DB::table('ad_campaigns')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::hasta($q, 'starts_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))
                ->count(),
            // La misma regla con la que la app los entrega: incluye los avisos sin campaña.
            'banners_live' => Banner::entregable()->count(),
            // Una pieza sin imagen se guarda bien y no se muestra: el fallo
            // más fácil de cometer y el más difícil de notar.
            'banners_without_image' => DB::table('banners as b')
                ->where('b.status', 1)
                ->whereNotExists(fn ($q) => $q->from('media_files as m')
                    ->whereColumn('m.entity_id', 'b.id')
                    ->where('m.entity_type', 'banners'))
                ->count(),
            'impressions_30d' => $impresiones,
            'clicks_30d' => $clics,
            'ctr_30d' => $impresiones > 0 ? round($clics / $impresiones * 100, 2) : null,
            'coupons_expiring' => DB::table('coupons')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta(
                    $q, 'ends_at', Carbon::today()->addDays(7)
                ))
                ->count(),
            'featured_expiring' => DB::table('featured_businesses')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta(
                    $q, 'ends_at', Carbon::today()->addDays(7)
                ))
                ->count(),
        ];
    }

    /* ---------------------------- COMERCIAL ---------------------------- */

    private function bloqueComercial(bool $veNegocios, bool $veProductos, bool $veConjuntos = false): array
    {
        $datos = [];

        if ($veNegocios) {
            $datos += [
                // Ya contado para el tablero. Ver `negociosEnTotal()`.
                'businesses_total' => $this->negociosEnTotal(),
                'businesses_hidden' => DB::table('businesses')->where('is_active', false)->count(),
                // Sin coordenadas no entra en el mapa de entregas; sin tipo no
                // aparece en ningún carrusel de la app. Dos formas de estar
                // dado de alta y ser invisible.
                'without_location' => DB::table('businesses')
                    ->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude')
                        ->orWhere('latitude', 0)->orWhere('longitude', 0))
                    ->count(),
                'without_type' => DB::table('businesses')->whereNull('business_category_id')->count(),
                'owners_without_business' => DB::table('owners as o')
                    ->whereNotExists(fn ($q) => $q->from('business_owners as ob')
                        ->whereColumn('ob.owner_id', 'o.id'))
                    ->count(),
                // El negocio sin dueño nadie lo administra: la tienda sale de la membresía activa.
                'businesses_without_owner' => DB::table('businesses as b')
                    ->whereNotExists(fn ($q) => $q->from('business_memberships as m')
                        ->join('roles as r', 'r.id', '=', 'm.role_id')
                        ->where('r.scope', 'business')->where('r.name', 'owner')
                        ->where('m.is_active', true)
                        ->whereColumn('m.business_id', 'b.id'))
                    ->count(),
            ];
        }

        if ($veProductos) {
            $datos += [
                // Ya contado para el tablero. Ver `productosEnTotal()`.
                'products_total' => $this->productosEnTotal(),
                'products_no_image' => DB::table('products')
                    ->where(fn ($q) => $q->whereNull('image')->orWhere('image', ''))
                    ->count(),
                'products_out_of_stock' => DB::table('business_products as pb')
                    ->leftJoin('v_inventory_availability as disp', 'disp.business_product_id', '=', 'pb.id')
                    ->where('pb.is_active', true)
                    ->whereRaw('COALESCE(disp.sellable_available, 0) <= 0')
                    ->count(),
                'categories_unassigned' => DB::table('categories as c')
                    ->whereNotExists(fn ($q) => $q->from('category_business_categories as ccb')
                        ->whereColumn('ccb.category_id', 'c.id'))
                    ->count(),
            ];
        }

        // Sin administrador que los confirme, los residentes quedan esperando a la central.
        if ($veConjuntos) {
            $datos['residents_pending'] = (int) DB::table('v_complex_active_residents')
                ->where('confirmation_status', 'pending')
                ->selectRaw('COUNT(DISTINCT user_id) as total')
                ->value('total');
        }

        return $datos;
    }

    /* ==================================================================
       REPORTES

       Cuatro miradas del mismo periodo. Tres cosas las gobiernan y valen para
       las cuatro:

       1. La VENTANA puede ser relativa ("últimos 30 días") o dos fechas
          concretas. Con solo la relativa no se podía cuadrar un mes cerrado
          contra su liquidación, que es para lo que Contabilidad abre esto.

       2. Toda cifra viene con la del PERIODO ANTERIOR de igual tamaño. Un
          ingreso de $3,3 M no dice si el mes fue bueno; al lado de los $2,9 M
          del mes pasado, sí. Es la diferencia entre un dato y una decisión.

       3. Los FILTROS acotan por negocio, municipio o tipo de negocio. Antes
          todo era agregado nacional y no había forma de responder "¿cómo va
          La Esquina?" ni "¿cómo va Soledad?", que es lo que pregunta
          Comercial.
       ================================================================== */

    /**
     * Rango en días, acotado para que nadie pida un año de golpe por error.
     *
     * Lo usa el panel de inicio, que sigue trabajando con ventanas relativas:
     * los reportes tienen su propia `ventanaDelReporte()` porque además
     * admiten dos fechas concretas.
     */
    public function rango(Request $request): int
    {
        $dias = (int) $request->query('range', 30);

        return max(1, min($dias, 365));
    }
}
