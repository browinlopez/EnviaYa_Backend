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
use App\Support\CifrasDeUnaVez;
use App\Support\FiltroDeFechas;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
        return $this->unaVez('sin_pago', fn () => $this->sinPagoAprobado()->count());
    }

    private function sinPagoAprobado(): Builder
    {
        return PedidosComoAntes::tabla()
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            ->whereNotExists(fn ($q) => (new PedidosDelPanel)->pagoAprobado($q));
    }

    /**
     * Los tres conteos compartidos y los que sume el tablero, en una sola ida a la base.
     *
     * Deja anotados los compartidos: los bloques de abajo los leen sin volver a contar.
     *
     * @param  array<string, Builder>  $otras  subconsultas de `CifrasDeUnaVez`
     * @return array<string, int>
     */
    public function totalesDelTablero(array $otras): array
    {
        $c = array_map('intval', CifrasDeUnaVez::de([
            'business' => CifrasDeUnaVez::contar(DB::table('businesses')),
            'products' => CifrasDeUnaVez::contar(DB::table('products')),
            'sin_pago' => CifrasDeUnaVez::contar($this->sinPagoAprobado()),
        ] + $otras));

        $this->yaContado += Arr::only($c, ['business', 'products', 'sin_pago']);

        return $c;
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

        $obligatorios = DomiciliaryDocument::enV3(DomiciliaryDocument::OBLIGATORIOS);

        $c = CifrasDeUnaVez::de([
            'activos' => CifrasDeUnaVez::contar(DB::table('couriers')->where('status', 1)),
            // Le faltan papeles a quien no tiene vigentes los cinco obligatorios.
            'completos' => CifrasDeUnaVez::contarGrupos(DB::table('courier_documents')
                ->select('courier_id')
                ->where('status', 1)
                ->whereIn('type', $obligatorios)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'expiration_date', $hoy))
                ->groupBy('courier_id')
                ->havingRaw('COUNT(DISTINCT type) = ?', [count($obligatorios)])),
            'expired' => CifrasDeUnaVez::contar(DB::table('courier_documents')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::antesDe($q, 'expiration_date', $hoy))),
            'expiring' => CifrasDeUnaVez::contar(DB::table('courier_documents')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'expiration_date', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta($q, 'expiration_date', $aviso))),
            'without_contract' => CifrasDeUnaVez::contar(DB::table('couriers')
                ->where('status', 1)->whereNull('contract_signed_at')),
            'incidents_open' => CifrasDeUnaVez::contar(DB::table('safety_incidents')
                ->whereIn('status', [0, 1])),
            'incidents_serious' => CifrasDeUnaVez::contar(DB::table('safety_incidents')
                ->whereIn('status', [0, 1])->where('severity', SafetyIncident::GRAVEDADES_V3['grave'])),
            'days_off' => CifrasDeUnaVez::sumar(DB::table('safety_incidents')
                ->where('occurred_at', '>=', Carbon::now()->subDays(90)), 'days_off'),
        ]);

        $activos = (int) $c['activos'];

        return [
            'expired' => (int) $c['expired'],
            'expiring' => (int) $c['expiring'],
            'couriers_active' => $activos,
            'couriers_incomplete' => max(0, $activos - (int) $c['completos']),
            'without_contract' => (int) $c['without_contract'],
            'incidents_open' => (int) $c['incidents_open'],
            'incidents_serious' => (int) $c['incidents_serious'],
            'days_off' => (int) $c['days_off'],
        ];
    }

    /* ----------------------------- CALIDAD ----------------------------- */

    private function bloqueCalidad(bool $vePqrs, bool $veResenas): array
    {
        $cifras = [];

        if ($vePqrs) {
            $abiertas = DB::table('support_requests')->whereIn('status', [0, 1]);

            $cifras += [
                'pqrs_open' => CifrasDeUnaVez::contar(clone $abiertas),
                'pqrs_unassigned' => CifrasDeUnaVez::contar((clone $abiertas)->whereNull('assigned_to')),
                // Fuera de plazo: es la única cifra de esta pantalla que
                // significa que alguien está esperando de más ahora mismo.
                'pqrs_overdue' => CifrasDeUnaVez::contar((clone $abiertas)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', Carbon::now())),
                'pqrs_resolved_30d' => CifrasDeUnaVez::contar(DB::table('support_requests')
                    ->whereIn('status', [2, 3])
                    ->where('resolved_at', '>=', Carbon::now()->subDays(30))),
            ];
        }

        if ($veResenas) {
            $desde = Carbon::now()->subDays(30);

            $cifras += [
                'negocios' => CifrasDeUnaVez::contar(DB::table('business_reviews')
                    ->where('created_at', '>=', $desde)->where('qualification', '<=', 2)),
                'repartidores' => CifrasDeUnaVez::contar(DB::table('courier_reviews')
                    ->where('created_at', '>=', $desde)->where('qualification', '<=', 2)),
            ];
        }

        if (! $cifras) {
            return [];
        }

        $c = array_map('intval', CifrasDeUnaVez::de($cifras));
        $datos = Arr::only($c, ['pqrs_open', 'pqrs_unassigned', 'pqrs_overdue', 'pqrs_resolved_30d']);

        if ($veResenas) {
            $datos['negative_reviews_30d'] = $c['negocios'] + $c['repartidores'];
        }

        return $datos;
    }

    /* ---------------------------- MARKETING ---------------------------- */

    private function bloqueMarketing(): array
    {
        $hoy = Carbon::today()->toDateString();
        $desde = Carbon::today()->subDays(29)->toDateString();

        $eventos = fn (string $tipo) => DB::table('banner_events')
            ->where('event_date', '>=', $desde)
            ->selectRaw('SUM(CASE WHEN type = ? THEN 1 ELSE 0 END)', [$tipo]);

        $c = CifrasDeUnaVez::de([
            'impresiones' => $eventos('impression'),
            'clics' => $eventos('click'),
            // «Vivo hoy» es empezo hoy o antes Y termina hoy o despues. Como
            // rangos: ver `FiltroDeFechas`.
            'campaigns_live' => CifrasDeUnaVez::contar(DB::table('ad_campaigns')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::hasta($q, 'starts_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))),
            // La misma regla con la que la app los entrega: incluye los avisos sin campaña.
            'banners_live' => CifrasDeUnaVez::contar(Banner::entregable()),
            // Una pieza sin imagen se guarda bien y no se muestra: el fallo
            // más fácil de cometer y el más difícil de notar.
            'banners_without_image' => CifrasDeUnaVez::contar(DB::table('banners as b')
                ->where('b.status', 1)
                ->whereNotExists(fn ($q) => $q->from('media_files as m')
                    ->whereColumn('m.entity_id', 'b.id')
                    ->where('m.entity_type', 'banners'))),
            'coupons_expiring' => CifrasDeUnaVez::contar(DB::table('coupons')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta(
                    $q, 'ends_at', Carbon::today()->addDays(7)
                ))),
            'featured_expiring' => CifrasDeUnaVez::contar(DB::table('featured_businesses')
                ->where('status', 1)
                ->tap(fn ($q) => FiltroDeFechas::desde($q, 'ends_at', $hoy))
                ->tap(fn ($q) => FiltroDeFechas::hasta(
                    $q, 'ends_at', Carbon::today()->addDays(7)
                ))),
        ]);

        $impresiones = (int) $c['impresiones'];
        $clics = (int) $c['clics'];

        return [
            'campaigns_live' => (int) $c['campaigns_live'],
            'banners_live' => (int) $c['banners_live'],
            'banners_without_image' => (int) $c['banners_without_image'],
            'impressions_30d' => $impresiones,
            'clicks_30d' => $clics,
            'ctr_30d' => $impresiones > 0 ? round($clics / $impresiones * 100, 2) : null,
            'coupons_expiring' => (int) $c['coupons_expiring'],
            'featured_expiring' => (int) $c['featured_expiring'],
        ];
    }

    /* ---------------------------- COMERCIAL ---------------------------- */

    private function bloqueComercial(bool $veNegocios, bool $veProductos, bool $veConjuntos = false): array
    {
        $cifras = [];

        if ($veNegocios) {
            $cifras += [
                'businesses_hidden' => CifrasDeUnaVez::contar(DB::table('businesses')->where('is_active', false)),
                // Sin coordenadas no entra en el mapa de entregas; sin tipo no
                // aparece en ningún carrusel de la app. Dos formas de estar
                // dado de alta y ser invisible.
                'without_location' => CifrasDeUnaVez::contar(DB::table('businesses')
                    ->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude')
                        ->orWhere('latitude', 0)->orWhere('longitude', 0))),
                'without_type' => CifrasDeUnaVez::contar(DB::table('businesses')->whereNull('business_category_id')),
                'owners_without_business' => CifrasDeUnaVez::contar(DB::table('owners as o')
                    ->whereNotExists(fn ($q) => $q->from('business_owners as ob')
                        ->whereColumn('ob.owner_id', 'o.id'))),
                // El negocio sin dueño nadie lo administra: la tienda sale de la membresía activa.
                'businesses_without_owner' => CifrasDeUnaVez::contar(DB::table('businesses as b')
                    ->whereNotExists(fn ($q) => $q->from('business_memberships as m')
                        ->join('roles as r', 'r.id', '=', 'm.role_id')
                        ->where('r.scope', 'business')->where('r.name', 'owner')
                        ->where('m.is_active', true)
                        ->whereColumn('m.business_id', 'b.id'))),
            ];
        }

        if ($veProductos) {
            $cifras += [
                'products_no_image' => CifrasDeUnaVez::contar(DB::table('products')
                    ->where(fn ($q) => $q->whereNull('image')->orWhere('image', ''))),
                'products_out_of_stock' => CifrasDeUnaVez::contar(DB::table('business_products as pb')
                    ->leftJoin('v_inventory_availability as disp', 'disp.business_product_id', '=', 'pb.id')
                    ->where('pb.is_active', true)
                    ->whereRaw('COALESCE(disp.sellable_available, 0) <= 0')),
                'categories_unassigned' => CifrasDeUnaVez::contar(DB::table('categories as c')
                    ->whereNotExists(fn ($q) => $q->from('category_business_categories as ccb')
                        ->whereColumn('ccb.category_id', 'c.id'))),
            ];
        }

        // Sin administrador que los confirme, los residentes quedan esperando a la central.
        if ($veConjuntos) {
            $cifras['residents_pending'] = DB::table('v_complex_active_residents')
                ->where('confirmation_status', 'pending')
                ->selectRaw('COUNT(DISTINCT user_id)');
        }

        $c = $cifras ? array_map('intval', CifrasDeUnaVez::de($cifras)) : [];
        $datos = [];

        // El mismo orden de llaves de antes; los totales ya contados no vuelven a la base.
        if ($veNegocios) {
            $datos += ['businesses_total' => $this->negociosEnTotal()] + Arr::only($c, [
                'businesses_hidden', 'without_location', 'without_type',
                'owners_without_business', 'businesses_without_owner',
            ]);
        }

        if ($veProductos) {
            $datos += ['products_total' => $this->productosEnTotal()]
                + Arr::only($c, ['products_no_image', 'products_out_of_stock', 'categories_unassigned']);
        }

        if ($veConjuntos) {
            $datos['residents_pending'] = $c['residents_pending'];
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
