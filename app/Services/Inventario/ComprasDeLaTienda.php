<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\ProductBusiness;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Proveedores y compras de una tienda: cada proveedor es de una sola y recibir suma existencias.
final class ComprasDeLaTienda
{
    // Cómo se le pagó al proveedor; solo se anota, no mueve caja (la compra es registro interno).
    public const FORMAS_DE_PAGO = ['efectivo' => 'cash', 'transferencia' => 'bank_transfer', 'credito' => 'store_credit'];

    // La compra sin proveedor cuelga de este, uno por tienda: la columna no admite vacío.
    public const SIN_PROVEEDOR = 'Sin proveedor';

    public function __construct(private readonly InventarioV3 $inventario) {}

    /** @return list<array<string, mixed>> */
    public function proveedores(int $negocioId): array
    {
        return DB::table('suppliers as s')->join('business_suppliers as bs', 'bs.supplier_id', '=', 's.id')
            ->where('bs.business_id', $negocioId)->where('bs.is_active', true)->where('s.name', '<>', self::SIN_PROVEEDOR)->orderBy('s.name')
            ->get(['s.id', 's.name', 's.phone', 's.email', 's.address', 's.notes'])
            ->map(fn ($f) => array_merge((array) $f, ['compras' => $this->comprasDe($negocioId, (int) $f->id)]))->values()->all();
    }

    /** @param array<string, mixed> $datos */
    public function guardarProveedor(int $negocioId, array $datos, ?int $id = null): int
    {
        $campos = array_intersect_key($datos, array_flip(['name', 'phone', 'email', 'address', 'notes']));

        return DB::transaction(function () use ($negocioId, $campos, $id) {
            if ($id !== null) {
                $this->proveedorDe($negocioId, $id);
                DB::table('suppliers')->where('id', $id)->update($campos);

                return $id;
            }

            $nuevo = (int) DB::table('suppliers')->insertGetId($campos + ['status' => 1]);
            DB::table('business_suppliers')->insert(['business_id' => $negocioId, 'supplier_id' => $nuevo, 'is_active' => true]);

            return $nuevo;
        });
    }

    // Con compras no se borra (las cuentas lo necesitan): solo deja de aparecer.
    public function retirarProveedor(int $negocioId, int $id): void
    {
        $this->proveedorDe($negocioId, $id);
        DB::table('business_suppliers')->where('business_id', $negocioId)->where('supplier_id', $id)->update(['is_active' => false]);
    }

    /** @return list<array<string, mixed>> */
    public function compras(int $negocioId, ?string $estado = null): array
    {
        return DB::table('purchase_orders as o')->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->where('o.business_id', $negocioId)->when($estado, fn ($q) => $q->where('o.status', $estado))
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'o.payment_method_id')
            ->orderByDesc('o.id')->limit(200)
            ->get(['o.id', 'o.status', 'o.total', 'o.notes', 'o.purchase_date', 'o.created_at', 's.id as supplier_id', 's.name as supplier_name', 's.phone as supplier_phone', 'pm.code as pago'])
            ->map(fn ($f) => $this->conFormaDePago($f))->values()->all();
    }

    /** @return array<string, mixed> */
    public function compra(int $negocioId, int $id): array
    {
        $orden = DB::table('purchase_orders as o')->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'o.payment_method_id')
            ->where('o.business_id', $negocioId)->where('o.id', $id)
            ->first(['o.id', 'o.status', 'o.total', 'o.notes', 'o.purchase_date', 'o.created_at', 's.id as supplier_id', 's.name as supplier_name', 's.phone as supplier_phone', 'pm.code as pago']);

        if ($orden === null) {
            throw new RuntimeException('no_existe');
        }

        $lineas = DB::table('purchase_order_items as i')
            ->join('business_products as bp', fn ($j) => $j->on('bp.product_id', '=', 'i.product_id')->where('bp.business_id', $negocioId))
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.purchase_order_id', $id)->orderBy('i.id')
            ->get(['i.id', 'i.product_id', 'p.name', 'i.quantity', 'i.purchase_price', 'bp.id as oferta_id', 'bp.display_unit', 'bp.unit_cost', 'bp.avg_cost',
                DB::raw('(select coalesce(sum(r.quantity),0) from app.purchase_receipt_items r where r.purchase_order_item_id = i.id) as recibido')]);

        $totalDevuelto = 0.0;
        $renglones = $lineas->map(function ($l) use ($id, &$totalDevuelto) {
            $f = UnidadDeVenta::factor($l->display_unit);
            $devuelto = $this->devueltoDe($id, (int) $l->id, (int) $l->oferta_id);
            $totalDevuelto += $devuelto * (float) $l->purchase_price;

            return [
                'id' => (int) $l->id, 'products_id' => (int) $l->product_id, 'name' => $l->name,
                'cantidad' => round((float) $l->quantity / $f, 3), 'recibido' => round((float) $l->recibido / $f, 3),
                'devuelto' => round($devuelto / $f, 3),
                'precio' => round((float) $l->purchase_price * $f, 2), 'costo_actual' => $l->unit_cost === null ? null : round((float) $l->unit_cost * $f, 2),
                'costo_promedio' => $l->avg_cost === null ? null : round((float) $l->avg_cost * $f, 2),
            ];
        })->values()->all();

        return array_merge($this->conFormaDePago($orden), ['total_devuelto' => round($totalDevuelto, 2), 'lineas' => $renglones]);
    }

    // Las cantidades llegan como las ve el tendero (libras, unidades) y se guardan en la unidad V3.
    /**
     * @param  list<array{products_id: int, cantidad: float, precio: float}>  $lineas
     */
    public function crearCompra(int $negocioId, ?int $proveedorId, array $lineas, ?string $nota, bool $borrador, ?int $autor, ?string $formaDePago = null): int
    {
        $proveedorId ??= $this->sinProveedor($negocioId);
        $this->proveedorDe($negocioId, $proveedorId);

        return DB::transaction(function () use ($negocioId, $proveedorId, $lineas, $nota, $borrador, $autor, $formaDePago) {
            [$filas, $total] = $this->renglones($negocioId, $lineas);

            $id = (int) DB::table('purchase_orders')->insertGetId([
                'business_id' => $negocioId, 'supplier_id' => $proveedorId, 'status' => $borrador ? 'borrador' : 'pedido',
                'total' => $total, 'notes' => $nota, 'created_by' => $autor, 'created_at' => now(), 'purchase_date' => now(),
                'payment_method_id' => $this->formaDePago($formaDePago),
            ]);
            DB::table('purchase_order_items')->insert(array_map(fn ($f) => $f + ['purchase_order_id' => $id], $filas));

            return $id;
        });
    }

    // «Llegó mercancía»: se anota y se recibe completa de una vez; la referencia evita repetirla.
    /**
     * @param  list<array{products_id: int, cantidad: float, precio: float}>  $lineas
     * @param  list<int>  $actualizarCosto
     * @return array{id: int, repetida: bool}
     */
    public function llegoMercancia(int $negocioId, ?int $proveedorId, array $lineas, ?string $nota, ?int $autor, ?string $formaDePago, string $referencia, array $actualizarCosto): array
    {
        return DB::transaction(function () use ($negocioId, $proveedorId, $lineas, $nota, $autor, $formaDePago, $referencia, $actualizarCosto) {
            DB::select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [$negocioId, "llego:{$referencia}"]);
            $ya = DB::table('purchase_receipts')->where('business_id', $negocioId)->where('reference', $referencia)->value('purchase_order_id');
            if ($ya !== null) {
                return ['id' => (int) $ya, 'repetida' => true];
            }

            $id = $this->crearCompra($negocioId, $proveedorId, $lineas, $nota, false, $autor, $formaDePago);
            $porProducto = [];
            foreach ($lineas as $l) {
                $porProducto[(int) $l['products_id']] = (float) $l['cantidad'];
            }
            $cantidades = [];
            foreach (DB::table('purchase_order_items')->where('purchase_order_id', $id)->get(['id', 'product_id']) as $item) {
                $cantidades[(int) $item->id] = $porProducto[(int) $item->product_id] ?? 0.0;
            }
            $this->recibir($negocioId, $id, $cantidades, $referencia, $actualizarCosto, $autor);

            return ['id' => $id, 'repetida' => false];
        });
    }

    // Mientras no llegue nada se cambia todo; los renglones se reescriben enteros.
    /**
     * @param  array{supplier_id?: int, notes?: string|null, forma_de_pago?: string|null, lineas?: list<array{products_id: int, cantidad: float, precio: float}>}  $cambios
     */
    public function editarCompra(int $negocioId, int $id, array $cambios): void
    {
        DB::transaction(function () use ($negocioId, $id, $cambios) {
            $estado = DB::table('purchase_orders')->where('business_id', $negocioId)->where('id', $id)->lockForUpdate()->value('status');
            if ($estado === null) {
                throw new RuntimeException('no_existe');
            }
            // El proveedor se puede poner después, aunque ya haya llegado: no cambia existencias.
            $soloProveedor = array_keys($cambios) === ['supplier_id'];
            if (! in_array($estado, ['borrador', 'pedido'], true) && ! ($soloProveedor && $estado !== 'cancelado')) {
                throw new RuntimeException('no_editable');
            }

            $orden = [];
            if (array_key_exists('supplier_id', $cambios)) {
                $this->proveedorDe($negocioId, (int) $cambios['supplier_id']);
                $orden['supplier_id'] = (int) $cambios['supplier_id'];
            }
            if (array_key_exists('notes', $cambios)) {
                $orden['notes'] = $cambios['notes'];
            }
            if (array_key_exists('forma_de_pago', $cambios)) {
                $orden['payment_method_id'] = $this->formaDePago($cambios['forma_de_pago']);
            }
            if (array_key_exists('lineas', $cambios)) {
                [$filas, $orden['total']] = $this->renglones($negocioId, $cambios['lineas']);
                DB::table('purchase_order_items')->where('purchase_order_id', $id)->delete();
                DB::table('purchase_order_items')->insert(array_map(fn ($f) => $f + ['purchase_order_id' => $id], $filas));
            }
            if ($orden !== []) {
                DB::table('purchase_orders')->where('id', $id)->update($orden);
            }
        });
    }

    // «Confirmar compra»: el borrador pasa a pedido; confirmar dos veces no falla.
    public function confirmar(int $negocioId, int $id): void
    {
        $estado = $this->estadoDe($negocioId, $id);
        if ($estado === 'pedido') {
            return;
        }
        if ($estado !== 'borrador') {
            throw new RuntimeException('no_confirmable');
        }
        DB::table('purchase_orders')->where('id', $id)->where('status', 'borrador')->update(['status' => 'pedido']);
    }

    // Lo que se le regresa al proveedor sale como `return_out`; nunca más de lo que llegó.
    /**
     * @param  array<int, float>  $cantidades  renglón => cantidad en la unidad del tendero
     * @return array{devueltos: int, repetida: bool}
     */
    public function devolver(int $negocioId, int $id, array $cantidades, string $clave, ?string $nota, ?int $autor): array
    {
        return DB::transaction(function () use ($negocioId, $id, $cantidades, $clave, $nota, $autor) {
            $estado = DB::table('purchase_orders')->where('business_id', $negocioId)->where('id', $id)->lockForUpdate()->value('status');
            if ($estado === null) {
                throw new RuntimeException('no_existe');
            }
            if (! in_array($estado, ['parcial', 'recibido'], true)) {
                throw new RuntimeException('no_devolvible');
            }

            $lineas = DB::table('purchase_order_items')->where('purchase_order_id', $id)->get()->keyBy('id');
            $devueltos = 0;
            $repetidos = 0;
            foreach ($cantidades as $lineaId => $cantidad) {
                $linea = $lineas->get($lineaId);
                if ($linea === null || $cantidad <= 0) {
                    continue;
                }
                $oferta = $this->ofertaDe($negocioId, (int) $linea->product_id);
                $enV3 = $this->inventario->enLaV3($oferta, (float) $cantidad);
                $evento = "devolucion-proveedor:{$id}:{$lineaId}:{$clave}";
                $yaEsta = DB::table('inventory_movements')->where('business_product_id', $oferta->id)->where('event_key', $evento)->exists();
                $recibido = (float) DB::table('purchase_receipt_items')->where('purchase_order_item_id', $lineaId)->sum('quantity');
                if (! $yaEsta && $enV3 > round($recibido - $this->devueltoDe($id, (int) $lineaId, (int) $oferta->id), 3)) {
                    throw new CantidadInvalida('No puedes devolver más de lo que llegó de un producto.');
                }
                $r = $this->inventario->registrar($oferta, 'return_out', -$enV3, $evento, $autor,
                    $nota ?? 'Devuelto al proveedor', 'devolucion_proveedor', (float) $linea->purchase_price);
                $r['repetido'] ? $repetidos++ : $devueltos++;
            }

            if ($devueltos + $repetidos === 0) {
                throw new CantidadInvalida('Indica cuánto devuelves de al menos un producto.');
            }

            return ['devueltos' => $devueltos, 'repetida' => $devueltos === 0];
        });
    }

    public function cancelar(int $negocioId, int $id): void
    {
        $estado = $this->estadoDe($negocioId, $id);
        if (! in_array($estado, ['borrador', 'pedido'], true)) {
            throw new RuntimeException('no_cancelable');
        }
        DB::table('purchase_orders')->where('id', $id)->update(['status' => 'cancelado']);
    }

    // La referencia hace que repetir la misma entrega no sume dos veces.
    /**
     * @param  array<int, float>  $cantidades  renglón => cantidad en la unidad del tendero
     * @param  list<int>  $actualizarCosto  products_id cuyo costo se reemplaza por el de esta compra
     * @return array{recibidos: int, estado: string, repetida: bool}
     */
    public function recibir(int $negocioId, int $id, array $cantidades, string $referencia, array $actualizarCosto, ?int $autor): array
    {
        return DB::transaction(function () use ($negocioId, $id, $cantidades, $referencia, $actualizarCosto, $autor) {
            $estado = DB::table('purchase_orders')->where('business_id', $negocioId)->where('id', $id)->lockForUpdate()->value('status');
            if ($estado === null) {
                throw new RuntimeException('no_existe');
            }

            $ya = DB::table('purchase_receipts')->where('purchase_order_id', $id)->where('reference', $referencia)->exists();
            if ($ya) {
                return ['recibidos' => 0, 'estado' => (string) $estado, 'repetida' => true];
            }
            if (! in_array($estado, ['pedido', 'parcial', 'borrador'], true)) {
                throw new RuntimeException('cerrada');
            }

            $recepcion = (int) DB::table('purchase_receipts')->insertGetId([
                'purchase_order_id' => $id, 'business_id' => $negocioId, 'received_by' => $autor, 'received_at' => now(), 'reference' => $referencia,
            ]);

            $lineas = DB::table('purchase_order_items')->where('purchase_order_id', $id)->get()->keyBy('id');
            $recibidos = 0;
            foreach ($cantidades as $lineaId => $cantidad) {
                $linea = $lineas->get($lineaId);
                if ($linea === null || $cantidad <= 0) {
                    continue;
                }
                $oferta = $this->ofertaDe($negocioId, (int) $linea->product_id);
                $enV3 = $this->inventario->enLaV3($oferta, (float) $cantidad);
                $movimiento = $this->inventario->recibir($oferta, $enV3, "compra:{$recepcion}:{$lineaId}", $autor, (float) $linea->purchase_price);
                DB::table('purchase_receipt_items')->insert([
                    'purchase_receipt_id' => $recepcion, 'purchase_order_id' => $id, 'purchase_order_item_id' => $lineaId,
                    'quantity' => $enV3, 'inventory_movement_id' => $movimiento,
                ]);
                if (in_array((int) $linea->product_id, $actualizarCosto, true)) {
                    DB::table('business_products')->where('id', $oferta->id)->update(['unit_cost' => $linea->purchase_price]);
                }
                $recibidos++;
            }

            if ($recibidos === 0) {
                throw new CantidadInvalida('Indica cuánto llegó de al menos un producto.');
            }

            $falta = DB::table('purchase_order_items as i')->where('i.purchase_order_id', $id)
                ->whereRaw('i.quantity > (select coalesce(sum(r.quantity),0) from app.purchase_receipt_items r where r.purchase_order_item_id = i.id)')
                ->exists();
            $nuevo = $falta ? 'parcial' : 'recibido';
            DB::table('purchase_orders')->where('id', $id)->update(['status' => $nuevo]);

            return ['recibidos' => $recibidos, 'estado' => $nuevo, 'repetida' => false];
        });
    }

    /**
     * @param  list<array{products_id: int, cantidad: float, precio: float}>  $lineas
     * @return array{0: list<array{product_id: int, quantity: float, purchase_price: float}>, 1: float}
     */
    private function renglones(int $negocioId, array $lineas): array
    {
        $total = 0.0;
        $filas = [];
        foreach ($lineas as $l) {
            $oferta = $this->ofertaDe($negocioId, (int) $l['products_id']);
            $cantidad = $this->inventario->enLaV3($oferta, (float) $l['cantidad']);
            if ($cantidad <= 0) {
                throw new CantidadInvalida('Cada producto necesita una cantidad mayor que cero.');
            }
            $precio = round((float) $l['precio'] / $oferta->factorDeLaUnidad(), 4);
            $total += (float) $l['cantidad'] * (float) $l['precio'];
            $filas[] = ['product_id' => (int) $l['products_id'], 'quantity' => $cantidad, 'purchase_price' => $precio];
        }

        return [$filas, round($total, 2)];
    }

    private function formaDePago(?string $forma): ?int
    {
        if ($forma === null) {
            return null;
        }
        $codigo = self::FORMAS_DE_PAGO[$forma] ?? throw new CantidadInvalida('Esa forma de pago no es válida.');

        return (int) DB::table('payment_methods')->where('code', $codigo)->value('id') ?: null;
    }

    /** @return array<string, mixed> */
    private function conFormaDePago(object $orden): array
    {
        $fila = (array) $orden;
        $fila['forma_de_pago'] = array_search($fila['pago'] ?? null, self::FORMAS_DE_PAGO, true) ?: null;
        unset($fila['pago']);
        $fila['total'] = (float) $fila['total'];

        return $fila;
    }

    // Lo ya devuelto de un renglón, en unidades de la V3 (positivo).
    private function devueltoDe(int $compraId, int $lineaId, int $ofertaId): float
    {
        return -(float) DB::table('inventory_movements')->where('business_product_id', $ofertaId)
            ->where('event_key', 'like', "devolucion-proveedor:{$compraId}:{$lineaId}:%")->sum('quantity_delta');
    }

    private function estadoDe(int $negocioId, int $id): string
    {
        $estado = DB::table('purchase_orders')->where('business_id', $negocioId)->where('id', $id)->value('status');
        if ($estado === null) {
            throw new RuntimeException('no_existe');
        }

        return (string) $estado;
    }

    private function sinProveedor(int $negocioId): int
    {
        $id = DB::table('suppliers as s')->join('business_suppliers as bs', 'bs.supplier_id', '=', 's.id')
            ->where('bs.business_id', $negocioId)->where('s.name', self::SIN_PROVEEDOR)->value('s.id');
        if ($id === null) {
            return $this->guardarProveedor($negocioId, ['name' => self::SIN_PROVEEDOR]);
        }
        DB::table('business_suppliers')->where('business_id', $negocioId)->where('supplier_id', $id)->update(['is_active' => true]);

        return (int) $id;
    }

    private function proveedorDe(int $negocioId, int $id): void
    {
        $es = DB::table('business_suppliers')->where('business_id', $negocioId)->where('supplier_id', $id)->where('is_active', true)->exists();
        if (! $es) {
            throw new RuntimeException('no_existe');
        }
    }

    private function ofertaDe(int $negocioId, int $productoId): ProductBusiness
    {
        $oferta = ProductBusiness::where('business_id', $negocioId)->where('product_id', $productoId)->first();
        if ($oferta === null) {
            throw new CantidadInvalida('Uno de los productos no está en tu tienda.');
        }

        return $oferta;
    }

    private function comprasDe(int $negocioId, int $proveedorId): int
    {
        return DB::table('purchase_orders')->where('business_id', $negocioId)->where('supplier_id', $proveedorId)->where('status', '<>', 'cancelado')->count();
    }
}
