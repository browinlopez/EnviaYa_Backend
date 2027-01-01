<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Business;
use App\Services\Inventario\VentaConInventario;
use App\Support\RangoDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LAS LECTURAS DE NEGOCIOS DEL PANEL INTERNO.
 *
 * §12 de `AGENTS.md` lo pide con estas palabras: «relaciones y scopes breves
 * en `Models/`, **consultas complejas en `Queries/`**». Y §21 concreta cuándo:
 * un listado con varios filtros o relaciones, un reporte con agregados, una
 * búsqueda por criterios especiales. Lo de aquí eran tres uniones y CUATRO
 * subconsultas de agregado escritas dentro de `NegociosApiController`.
 *
 * NO SE CAMBIA NI UNA COMA DE LAS CONSULTAS. Se mueven, con sus comentarios,
 * que es lo único que las hace mantenibles: cada uno cuenta un error que ya
 * se cometió.
 *
 * Y §21 §4 DICE CUÁNDO **NO** HACER ESTO, que importa igual: «no crear
 * `FindOrderQuery`, `OrderRepository`, `OrderReader` y `OrderFinder` para una
 * única instrucción». Por eso esta clase agrupa las TRES lecturas del mismo
 * recurso en vez de ser tres clases de un método, y por eso no se tocaron los
 * controladores cuyas consultas son una sola instrucción: ahí un `Queries/`
 * sería la ceremonia que §05 prohíbe.
 *
 * DEVUELVE DATOS, NO RESPUESTAS. El controlador sigue siendo quien responde,
 * quien decide el código HTTP y quien pasa las filas por el presentador de
 * imágenes. Una Query que devolviera un `JsonResponse` sería un controlador
 * con otro nombre.
 */
class NegociosDelPanel
{
    // Estado «entregado»; público porque en la V3 aún no filtra nada hasta pasar los pedidos.
    public function __construct(public readonly int $entregado) {}

    /**
     * El listado con su municipio, su departamento, su tipo, su dueño y tres
     * agregados.
     *
     * LOS AGREGADOS VAN EN SUBCONSULTAS Y NO EN JOINS.
     *
     * Unir `products_business` y `orderssales` a la vez produce un producto
     * cartesiano: cada pedido se repite una vez por producto del negocio. Los
     * COUNT(DISTINCT) sobrevivían, pero SUM() no tiene DISTINCT y las ventas
     * salían multiplicadas por el número de productos (con 186 productos,
     * $53.000 se mostraban como $9.858.000).
     *
     * `stdClass` y no `object`: los genericos de `Collection` son
     * INVARIANTES, asi que `Collection<int, object>` NO acepta un
     * `Collection<int, stdClass>` aunque un stdClass sea un object. Es la
     * misma trampa que `TorreDeControlController::ultimaPosicion()`.
     */
    public function consultaDelListado(?array $rango = null): Builder
    {
        return RangoDeFechas::recortar(DB::table('businesses as b'), $rango, 'b.created_at')
            ->orderBy('b.name')
            // El id desempata dos tiendas con el mismo nombre entre páginas.
            ->orderBy('b.id')
            ->leftJoin('organizations as org', 'org.id', '=', 'b.organization_id')
            ->leftJoin('municipalities as m', 'm.id', '=', 'b.municipality_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'm.department_id')
            ->leftJoin('business_categories as cb', 'cb.id', '=', 'b.business_category_id')
            ->leftJoin('residential_complexes as rc', 'rc.id', '=', 'b.complex_id')
            ->select([
                'b.id as busines_id', 'b.name', 'b.phone', 'b.address', 'b.qualification',
                // La razón social y el NIT viven en la organización; sin razón propia lleva el nombre.
                DB::raw('NULLIF(org.legal_name, b.name) as "razonSocial_DCD"'), 'org.tax_id as NIT',
                'b.logo', 'b.description', 'b.latitude', 'b.longitude',
                'b.business_category_id as type', DB::raw('b.is_active::int as state'),
                // El editor se siembra con esta fila: sin el tope, guardar
                // cualquier otro cambio lo mandaba vacío y lo borraba.
                'b.credit_debt_cap',
                'b.municipality_id', 'm.name as municipality_name',
                'dp.id as department_id', 'dp.name as department_name',
                'cb.name as type_name',
                'b.complex_id', 'rc.name as complex_name',
                // La revisión de la central: el panel cuenta y filtra las pendientes con esto.
                'b.approval_status', 'b.approval_reviewed_at', 'b.approval_rejection_reason',
                'b.created_at',
                DB::raw('COALESCE(vt.pedidos, 0) as orders_count'), DB::raw('COALESCE(vt.ventas, 0) as revenue'),
            ])
            // Lo vendido y entregado, app y mostrador, con el importe que es de la tienda (sin domicilio).
            ->leftJoinSub(
                DB::table('sales')->where('sales.status', 'completed')->groupBy('sales.business_id')
                    ->select('sales.business_id')->selectRaw('COUNT(*) as pedidos')
                    ->selectRaw('SUM('.VentasDelNegocio::IMPORTE_APP.') as ventas'),
                'vt', 'vt.business_id', '=', 'b.id',
            )
            ->selectSub(
                DB::table('business_products as bp')->selectRaw('COUNT(*)')
                    ->whereColumn('bp.business_id', 'b.id')->where('bp.is_active', true),
                'products_count',
            )
            // El dueño en subconsulta: unir `business_owners` repetiría la fila si tuviera dos vínculos.
            ->selectSub(
                DB::table('business_owners as ob')
                    ->join('owners as o', 'o.id', '=', 'ob.owner_id')
                    ->join('users as u', 'u.id', '=', 'o.user_id')
                    ->selectRaw('u.name')
                    ->whereColumn('ob.business_id', 'b.id')
                    ->limit(1),
                'owner_name',
            )
            ->selectSub(
                DB::table('users as ur')->select('ur.name')->whereColumn('ur.id', 'b.approval_reviewed_by'),
                'approval_reviewed_by_name',
            );
    }

    // Las ocultas salen con `state` 0: el selector deja elegirlas, como el listado.
    /** @param  list<int>  $ids */
    public function opciones(string $buscar, array $ids, int $limite): Collection
    {
        $como = '%'.addcslashes($buscar, '%_\\').'%';

        return DB::table('businesses as b')
            ->leftJoin('organizations as org', 'org.id', '=', 'b.organization_id')
            ->leftJoin('business_categories as cb', 'cb.id', '=', 'b.business_category_id')
            ->when($ids, fn ($q) => $q->whereIntegerInRaw('b.id', $ids))
            ->when(! $ids && $buscar !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('b.name', 'ilike', $como)
                ->orWhere('org.tax_id', 'ilike', $como)
                ->orWhere('b.address', 'ilike', $como)))
            ->orderBy('b.name')
            ->limit($limite)
            ->get([
                'b.id as busines_id', 'b.name', 'org.tax_id as NIT', 'b.address',
                'cb.name as type_name', 'b.logo', DB::raw('b.is_active::int as state'),
            ]);
    }

    public function ficha(int|string $id): ?stdClass
    {
        $negocio = Business::with('municipality.department', 'category', 'owners', 'conjunto')->find($id);

        if (! $negocio) {
            return null;
        }

        // La fila de antes (`b.*` de MySQL): el modelo ya publica los nombres de entonces.
        return (object) array_merge($negocio->makeHidden(['municipality', 'category', 'owners', 'conjunto'])->toArray(), [
            'accepting_orders' => (int) $negocio->accepting_orders,
            'municipality_name' => $negocio->municipality?->name,
            'department_id' => $negocio->municipality?->department?->id,
            'department_name' => $negocio->municipality?->department?->name,
            'type_name' => $negocio->category?->name,
            'complex_id' => $negocio->complex_id !== null ? (int) $negocio->complex_id : null,
            'complex_name' => $negocio->conjunto?->name,
            // El editor maneja un solo dueño; con varios vínculos toma el primero, como el listado.
            'owner_id' => $negocio->owners->first()?->id,
            // El modelo las oculta para la app; la ficha del panel sí necesita saber quién revisó.
            'approval_status' => $negocio->approval_status,
            'approval_reviewed_at' => $negocio->approval_reviewed_at?->toIso8601String(),
            'approval_reviewed_by_name' => $negocio->approval_reviewed_by
                ? DB::table('users')->where('id', $negocio->approval_reviewed_by)->value('name')
                : null,
            'approval_rejection_reason' => $negocio->approval_rejection_reason,
            // Solo lectura: lo escoge la tienda en su panel; con el módulo apagado cuenta como sin.
            'vende_con_inventario' => app(VentaConInventario::class)->activa((int) $negocio->id),
        ], (array) $this->vendido((int) $negocio->id));
    }

    // Las cifras del listado (`orders_count`, `revenue`): la tarjeta del pedido no baja la lista.
    private function vendido(int $negocioId): object
    {
        return DB::table('sales')->where('sales.status', 'completed')->where('sales.business_id', $negocioId)
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM('.VentasDelNegocio::IMPORTE_APP.'), 0) as revenue')
            ->first();
    }

    public function departamentosConMunicipios(): Collection
    {
        $municipios = DB::table('municipalities')
            ->orderBy('name')
            ->get(['id', 'name', 'department_id'])
            ->groupBy('department_id');

        return DB::table('departments')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function ($d) use ($municipios) {
                $d->municipalities = ($municipios[$d->id] ?? collect())
                    ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])
                    ->values();

                return $d;
            })
            // Un departamento sin municipios cargados no sirve para elegir.
            ->filter(fn ($d) => count($d->municipalities) > 0)
            ->values();
    }
}
