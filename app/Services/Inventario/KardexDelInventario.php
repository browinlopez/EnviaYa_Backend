<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\ProductBusiness;
use App\Support\UnidadDeVenta;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Lo que hay de cada producto, cómo llegó ahí y los ajustes a mano con su motivo.
final class KardexDelInventario
{
    // El tendero ve libras y la V3 guarda gramos: toda cantidad se divide por esto al mostrarse.
    private const FACTOR = "(CASE WHEN bp.display_unit = 'lb' THEN 500 ELSE 1 END)";

    // El inventario vale a costo promedio; sin compras registradas, al costo de referencia.
    private const COSTO = 'coalesce(bp.avg_cost, bp.unit_cost)';

    // Lo que se pagó en la última compra no cancelada: con eso arranca el precio al anotar otra.
    private const ULTIMO_COSTO = '(select i.purchase_price from app.purchase_order_items i'
        .' join app.purchase_orders o on o.id = i.purchase_order_id'
        .' where o.business_id = bp.business_id and i.product_id = bp.product_id'
        ." and o.status not in ('borrador', 'cancelado') order by o.id desc, i.id desc limit 1)";

    // Se acabó solo lo que alguna vez tuvo inventario; lo nunca contado va aparte.
    private const CON_MOVIMIENTOS = 'exists (select 1 from app.inventory_movements m where m.business_product_id = bp.id)';

    private const AGOTADO = 'bp.is_active and '.self::CON_MOVIMIENTOS.' and coalesce(a.sellable_available, 0) <= 0';

    private const SIN_CONTAR = 'bp.is_active and not '.self::CON_MOVIMIENTOS;

    public const MOTIVOS = ['merma', 'dano', 'vencido', 'consumo_propio', 'regalo', 'robo', 'correccion'];

    // Merma, daño y vencido son pérdida (`waste`); lo demás es un ajuste común.
    private const DE_MERMA = ['merma', 'dano', 'vencido'];

    // Solo «corrección» puede sumar: lo demás es mercancía que salió.
    private const SOLO_SALIDA = ['merma', 'dano', 'vencido', 'consumo_propio', 'regalo', 'robo'];

    public function __construct(
        private readonly InventarioV3 $inventario,
        private readonly AjustesDeInventario $ajustes,
        private readonly AlertasDeInventario $alertas,
    ) {}

    /**
     * @param  array{q?: string|null, categoria?: int|null, filtro?: string|null, pagina?: int|null, por_pagina?: int|null}  $filtros
     * @return array<string, mixed>
     */
    public function existencias(int $negocioId, array $filtros = []): array
    {
        $minimo = $this->minimoSql($negocioId);
        $filas = $this->base($negocioId)
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w
                ->where('p.name', 'ilike', '%'.addcslashes((string) $texto, '%_\\').'%')->orWhere('p.barcode', (string) $texto)))
            ->when($filtros['categoria'] ?? null, fn ($q, $c) => $q->whereRaw('coalesce(bp.category_id, p.category_id) = ?', [(int) $c]))
            ->when(($filtros['filtro'] ?? null) === 'negativos', fn ($q) => $q->where('a.on_hand', '<', 0))
            ->when(($filtros['filtro'] ?? null) === 'bajo_minimo', fn ($q) => $q
                ->whereRaw("{$minimo} IS NOT NULL AND coalesce(a.sellable_available, 0) / ".self::FACTOR." <= {$minimo}"))
            ->when(($filtros['filtro'] ?? null) === 'agotados', fn ($q) => $q->whereRaw(self::AGOTADO))
            ->when(($filtros['filtro'] ?? null) === 'sin_contar', fn ($q) => $q->whereRaw(self::SIN_CONTAR))
            ->when(($filtros['filtro'] ?? null) === 'por_vencer', fn ($q) => $q->whereIn('bp.id',
                array_column($this->porVencer($negocioId), 'business_product_id')));

        $total = (clone $filas)->count();
        $porPagina = min(max((int) ($filtros['por_pagina'] ?? 50), 1), 200);
        $pagina = max((int) ($filtros['pagina'] ?? 1), 1);

        $lista = $filas->orderBy('p.name')->orderBy('bp.id')->offset(($pagina - 1) * $porPagina)->limit($porPagina)
            ->get($this->columnas($minimo))->map(fn ($f) => $this->fila($f))->values()->all();

        return ['existencias' => $lista, 'pagina' => $pagina, 'por_pagina' => $porPagina, 'total' => $total,
            'totales' => $this->totales($negocioId, $minimo)];
    }

    /** @return array<string, mixed>|null */
    public function existenciaDe(int $negocioId, int $ofertaId): ?array
    {
        $minimo = $this->minimoSql($negocioId);
        $f = $this->base($negocioId)->where('bp.id', $ofertaId)->first($this->columnas($minimo));

        return $f === null ? null : $this->fila($f);
    }

    /**
     * @param  array{producto?: int|null, desde?: string|null, hasta?: string|null, tipo?: string|null, pagina?: int|null, por_pagina?: int|null}  $filtros
     * @return array<string, mixed>
     */
    public function movimientos(int $negocioId, array $filtros = []): array
    {
        $ofertas = DB::table('business_products')->where('business_id', $negocioId)->select('id');
        if (($filtros['producto'] ?? null) !== null) {
            $ofertas->where('product_id', (int) $filtros['producto']);
        }

        // El saldo después se suma sobre toda la historia del producto, antes de filtrar fechas.
        $conSaldo = DB::table('inventory_movements as m')->whereIn('m.business_product_id', $ofertas)
            ->select('m.*', DB::raw('sum(m.quantity_delta) over (partition by m.business_product_id order by m.id) as saldo'));

        $zona = (string) (DB::table('businesses')->where('id', $negocioId)->value('timezone') ?: config('app.timezone'));
        $q = $this->kardex($conSaldo)
            ->when($filtros['desde'] ?? null, fn ($q, $d) => $q->where('k.created_at', '>=', Carbon::parse((string) $d, $zona)->startOfDay()))
            ->when($filtros['hasta'] ?? null, fn ($q, $h) => $q->where('k.created_at', '<=', Carbon::parse((string) $h, $zona)->endOfDay()))
            ->when($filtros['tipo'] ?? null, fn ($q, $t) => $q->where('k.movement_type', (string) $t));

        $total = (clone $q)->count();
        $porPagina = min(max((int) ($filtros['por_pagina'] ?? 50), 1), 200);
        $pagina = max((int) ($filtros['pagina'] ?? 1), 1);
        $lista = $q->orderByDesc('k.id')->offset(($pagina - 1) * $porPagina)->limit($porPagina)->get()
            ->map(fn ($m) => $this->movimiento($m))->values()->all();

        return ['movimientos' => $lista, 'pagina' => $pagina, 'por_pagina' => $porPagina, 'total' => $total];
    }

    /** @return array<string, mixed>|null */
    public function movimiento(object|int $m): ?array
    {
        if (is_int($m)) {
            $con = DB::table('inventory_movements as m')->where('m.id', $m)
                ->select('m.*', DB::raw('(select sum(x.quantity_delta) from app.inventory_movements x
                    where x.business_product_id = m.business_product_id and x.id <= m.id) as saldo'));
            $m = $this->kardex($con)->first();
            if ($m === null) {
                return null;
            }
        }

        $f = UnidadDeVenta::factor($m->display_unit);

        return [
            'id' => (int) $m->id,
            'fecha' => Carbon::parse($m->created_at)->toIso8601String(),
            'products_id' => (int) $m->product_id,
            'name' => $m->product_name,
            'unidad' => UnidadDeVenta::deLaV3($m->sale_unit, $m->display_unit),
            'tipo' => $m->movement_type,
            'motivo' => $m->reason,
            'cantidad' => round((float) $m->quantity_delta / $f, 3),
            'saldo_despues' => round((float) $m->saldo / $f, 3),
            'costo' => $m->unit_cost === null ? null : round((float) $m->unit_cost * $f, 2),
            'nota' => $m->notes,
            'quien' => $m->created_by === null ? null : ['id' => (int) $m->created_by, 'name' => $m->user_name],
            'referencia' => $this->referencia($m),
        ];
    }

    // La clave hace que el mismo botón dos veces (red lenta, doble toque) ajuste una sola vez.
    /** @return array{movimiento: array<string, mixed>|null, existencia: array<string, mixed>|null, repetido: bool} */
    public function ajustarManual(int $negocioId, int $productoId, string $direccion, float $cantidad, string $motivo,
        ?string $nota, string $clave, ?int $autor): array
    {
        if (! in_array($motivo, self::MOTIVOS, true)) {
            throw new CantidadInvalida('Elige un motivo de la lista.');
        }
        if ($direccion === 'entrada' && in_array($motivo, self::SOLO_SALIDA, true)) {
            throw new CantidadInvalida('Ese motivo solo sirve para sacar mercancía. Para sumar usa «Corrección».');
        }

        $oferta = ProductBusiness::where('business_id', $negocioId)->where('product_id', $productoId)->first()
            ?? throw new CantidadInvalida('Ese producto no está en tu tienda.');
        $enV3 = $this->inventario->enLaV3($oferta, $cantidad);
        if ($enV3 <= 0) {
            throw new CantidadInvalida('La cantidad debe ser mayor que cero.');
        }

        $tipo = $direccion === 'entrada' ? 'adjustment_in' : (in_array($motivo, self::DE_MERMA, true) ? 'waste' : 'adjustment_out');
        $r = DB::transaction(fn () => $this->inventario->registrar($oferta, $tipo, $direccion === 'entrada' ? $enV3 : -$enV3,
            "ajuste-manual:{$clave}", $autor, $nota, $motivo));

        return ['movimiento' => $this->movimiento($r['id']), 'existencia' => $this->existenciaDe($negocioId, (int) $oferta->id),
            'repetido' => $r['repetido']];
    }

    private function base(int $negocioId): Builder
    {
        return DB::table('business_products as bp')->join('products as p', 'p.id', '=', 'bp.product_id')
            ->leftJoin('categories as c', 'c.id', '=', DB::raw('coalesce(bp.category_id, p.category_id)'))
            ->leftJoin('v_inventory_availability as a', 'a.business_product_id', '=', 'bp.id')
            ->where('bp.business_id', $negocioId);
    }

    /** @return list<mixed> */
    private function columnas(string $minimo): array
    {
        return ['bp.id', 'bp.product_id', 'p.name', 'p.barcode', 'p.image', 'bp.is_active', 'bp.sale_unit', 'bp.display_unit',
            DB::raw('coalesce(bp.category_id, p.category_id) as category_id'), 'c.name as category_name',
            DB::raw('a.business_product_id is not null as con_registro'),
            DB::raw('coalesce(a.on_hand, 0) as on_hand'), DB::raw('coalesce(a.reserved, 0) as reserved'),
            DB::raw('coalesce(a.sellable_available, 0) as sellable'), DB::raw("{$minimo} as minimo"),
            DB::raw(self::COSTO.' as costo'), DB::raw(self::ULTIMO_COSTO.' as ultimo_costo')];
    }

    /** @return array<string, mixed> */
    private function fila(object $f): array
    {
        $factor = UnidadDeVenta::factor($f->display_unit);
        $fisico = round((float) $f->on_hand / $factor, 3);
        $disponible = round((float) $f->sellable / $factor, 3);
        $minimo = $f->minimo === null ? null : (float) $f->minimo;
        $costo = $f->costo === null ? null : (float) $f->costo;

        return [
            'business_product_id' => (int) $f->id, 'products_id' => (int) $f->product_id, 'name' => $f->name,
            'barcode' => $f->barcode, 'image' => $f->image ?: null, 'category_id' => $f->category_id === null ? null : (int) $f->category_id,
            'category' => $f->category_name, 'unidad' => UnidadDeVenta::deLaV3($f->sale_unit, $f->display_unit),
            'is_active' => (bool) $f->is_active, 'con_registro' => (bool) $f->con_registro,
            'fisico' => $fisico, 'apartado' => round((float) $f->reserved / $factor, 3), 'disponible' => $disponible,
            'minimo' => $minimo, 'costo_promedio' => $costo === null ? null : round($costo * $factor, 2),
            'ultimo_costo' => $f->ultimo_costo === null ? null : round((float) $f->ultimo_costo * $factor, 2),
            // Lo vendido de más no vale nada: un stock negativo cuenta como cero.
            'valor' => $costo === null ? 0.0 : round(max((float) $f->on_hand, 0) * $costo, 2),
            'negativo' => (float) $f->on_hand < 0,
            'bajo_minimo' => $minimo !== null && $disponible <= $minimo,
        ];
    }

    /** @return array{valor: float, productos: int, en_negativo: int, bajo_minimo: int, agotados: int, por_vencer: int, sin_contar: int} */
    private function totales(int $negocioId, string $minimo): array
    {
        $t = $this->base($negocioId)->first([
            DB::raw('coalesce(sum(greatest(coalesce(a.on_hand, 0), 0) * coalesce('.self::COSTO.', 0)), 0) as valor'),
            DB::raw('count(*) as productos'),
            DB::raw('count(*) filter (where a.on_hand < 0) as en_negativo'),
            DB::raw("count(*) filter (where {$minimo} IS NOT NULL AND coalesce(a.sellable_available, 0) / ".self::FACTOR." <= {$minimo}) as bajo_minimo"),
            DB::raw('count(*) filter (where '.self::AGOTADO.') as agotados'),
            DB::raw('count(*) filter (where '.self::SIN_CONTAR.') as sin_contar'),
        ]);

        return ['valor' => round((float) $t->valor, 2), 'productos' => (int) $t->productos,
            'en_negativo' => (int) $t->en_negativo, 'bajo_minimo' => (int) $t->bajo_minimo, 'agotados' => (int) $t->agotados,
            'por_vencer' => count($this->porVencer($negocioId)), 'sin_contar' => (int) $t->sin_contar];
    }

    // Con los días de aviso de la tienda aunque tenga apagado el aviso al celular.
    /** @return list<array<string, mixed>> */
    private function porVencer(int $negocioId): array
    {
        return $this->alertas->porVencer($negocioId, $this->ajustes->de($negocioId)['expiry_days']);
    }

    // Como las alertas: lo que va al peso solo tiene mínimo si el tendero se lo puso.
    private function minimoSql(int $negocioId): string
    {
        $general = (int) $this->ajustes->de($negocioId)['default_min_stock'];

        return "coalesce(bp.min_stock, CASE WHEN bp.sale_unit = 'unit' THEN {$general} END)";
    }

    private function kardex(Builder $movimientos): Builder
    {
        return DB::query()->fromSub($movimientos, 'k')
            ->join('business_products as bp', 'bp.id', '=', 'k.business_product_id')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'k.created_by')
            ->leftJoin('sale_items as si', 'si.id', '=', 'k.sale_item_id')
            ->leftJoin('sales as s', 's.id', '=', 'si.sale_id')
            ->leftJoin('purchase_receipt_items as pri', 'pri.inventory_movement_id', '=', 'k.id')
            ->select('k.*', 'bp.product_id', 'bp.sale_unit', 'bp.display_unit', 'p.name as product_name', 'u.name as user_name',
                's.id as sale_id', 's.channel as sale_channel', 'pri.purchase_order_id');
    }

    /** @return array{tipo: string|null, id: int|null} */
    private function referencia(object $m): array
    {
        $clave = (string) $m->event_key;

        return match (true) {
            $m->sale_id !== null && $m->movement_type === 'return_in' => ['tipo' => 'devolucion', 'id' => (int) $m->sale_id],
            $m->sale_id !== null => ['tipo' => $m->sale_channel === 'pos' ? 'venta' : 'pedido', 'id' => (int) $m->sale_id],
            $m->purchase_order_id !== null => ['tipo' => 'compra', 'id' => (int) $m->purchase_order_id],
            (bool) preg_match('/^ajuste:conteo:(\d+)$/', $clave, $x) => ['tipo' => 'conteo', 'id' => (int) $x[1]],
            (bool) preg_match('/^traslado:(\d+):/', $clave, $x) => ['tipo' => 'traslado', 'id' => (int) $x[1]],
            (bool) preg_match('/^devolucion-proveedor:(\d+):/', $clave, $x) => ['tipo' => 'compra', 'id' => (int) $x[1]],
            $clave === 'apertura' => ['tipo' => 'apertura', 'id' => null],
            str_starts_with($clave, 'ajuste') => ['tipo' => 'ajuste', 'id' => null],
            default => ['tipo' => null, 'id' => null],
        };
    }
}
