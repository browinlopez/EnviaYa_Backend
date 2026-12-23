<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\ProductBusiness;
use App\Services\NegocioDelUsuario;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Mercancía entre tiendas del mismo dueño: sale al enviar, entra al recibir y vuelve si se cancela.
final class TrasladosEntreTiendas
{
    public function __construct(
        private readonly InventarioV3 $inventario,
        private readonly NegocioDelUsuario $negocios,
    ) {}

    // A dónde puede mandar: las otras tiendas que este dueño administra.
    /** @return list<array{id: int, name: string}> */
    public function destinos(int $negocioId, int $usuario): array
    {
        return $this->negocios->negociosDe($usuario)->reject(fn ($b) => (int) $b->id === $negocioId)
            ->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) $b->name])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function lista(int $negocioId, ?string $estado = null, ?string $direccion = null): array
    {
        $ids = DB::table('inventory_transfers')
            ->where(fn ($q) => match ($direccion) {
                'enviados' => $q->where('from_business_id', $negocioId),
                'recibidos' => $q->where('to_business_id', $negocioId),
                default => $q->where('from_business_id', $negocioId)->orWhere('to_business_id', $negocioId),
            })
            ->when($estado, fn ($q) => $q->where('status', $estado))
            ->orderByDesc('id')->limit(200)->pluck('id');

        return $ids->map(fn ($id) => $this->ver($negocioId, (int) $id))->values()->all();
    }

    public function porRecibir(int $negocioId): int
    {
        return DB::table('inventory_transfers')->where('to_business_id', $negocioId)->where('status', 'enviado')->count();
    }

    /** @return array<string, mixed> */
    public function ver(int $negocioId, int $id): array
    {
        $t = DB::table('inventory_transfers as t')
            ->join('businesses as o', 'o.id', '=', 't.from_business_id')
            ->join('businesses as d', 'd.id', '=', 't.to_business_id')
            ->leftJoin('users as uc', 'uc.id', '=', 't.created_by')
            ->leftJoin('users as ur', 'ur.id', '=', 't.received_by')
            ->where('t.id', $id)->where(fn ($q) => $q->where('t.from_business_id', $negocioId)->orWhere('t.to_business_id', $negocioId))
            ->first(['t.*', 'o.name as origen', 'd.name as destino', 'uc.name as creador', 'ur.name as receptor']);
        if ($t === null) {
            throw new RuntimeException('no_existe');
        }

        $lineas = DB::table('inventory_transfer_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->join('business_products as bp', fn ($j) => $j->on('bp.product_id', '=', 'i.product_id')->where('bp.business_id', '=', $t->from_business_id))
            ->where('i.transfer_id', $id)->orderBy('i.id')
            ->get(['i.*', 'p.name', 'bp.sale_unit', 'bp.display_unit']);

        $costo = 0.0;
        $renglones = $lineas->map(function ($l) use (&$costo) {
            $f = UnidadDeVenta::factor($l->display_unit);
            $recibido = $l->received_quantity === null ? null : (float) $l->received_quantity;
            $costo += (float) $l->quantity * (float) ($l->unit_cost ?? 0);

            return [
                'id' => (int) $l->id, 'products_id' => (int) $l->product_id, 'name' => $l->name,
                'unidad' => UnidadDeVenta::deLaV3($l->sale_unit, $l->display_unit),
                'cantidad' => round((float) $l->quantity / $f, 3),
                'recibido' => $recibido === null ? null : round($recibido / $f, 3),
                'faltante' => $recibido === null ? null : round(((float) $l->quantity - $recibido) / $f, 3),
                'costo' => $l->unit_cost === null ? null : round((float) $l->unit_cost * $f, 2),
            ];
        })->values()->all();

        return [
            'id' => (int) $t->id, 'status' => $t->status,
            'origen' => ['id' => (int) $t->from_business_id, 'name' => $t->origen],
            'destino' => ['id' => (int) $t->to_business_id, 'name' => $t->destino],
            'direccion' => (int) $t->from_business_id === $negocioId ? 'enviado' : 'recibido',
            'nota' => $t->notes,
            'creado_por' => $t->created_by === null ? null : ['id' => (int) $t->created_by, 'name' => $t->creador],
            'recibido_por' => $t->received_by === null ? null : ['id' => (int) $t->received_by, 'name' => $t->receptor],
            'created_at' => Carbon::parse($t->created_at)->toIso8601String(),
            'received_at' => $t->received_at === null ? null : Carbon::parse($t->received_at)->toIso8601String(),
            'cancelled_at' => $t->cancelled_at === null ? null : Carbon::parse($t->cancelled_at)->toIso8601String(),
            'costo_total' => round($costo, 2),
            'con_faltante' => collect($renglones)->contains(fn ($r) => ($r['faltante'] ?? 0) > 0),
            'lineas' => $renglones,
        ];
    }

    // La salida del origen nunca se frena: el stock puede quedar negativo, como en una venta.
    /**
     * @param  list<array{products_id: int, cantidad: float}>  $lineas
     * @return array{id: int, repetido: bool}
     */
    public function enviar(int $origen, int $destino, array $lineas, ?string $nota, ?string $clave, int $autor): array
    {
        if ($origen === $destino) {
            throw new CantidadInvalida('Elige otra tienda como destino.');
        }
        if (! $this->negocios->administra($autor, $destino) || ! $this->negocios->administra($autor, $origen)) {
            throw new RuntimeException('no_es_tuya');
        }

        return DB::transaction(function () use ($origen, $destino, $lineas, $nota, $clave, $autor) {
            if ($clave !== null) {
                $ya = DB::table('inventory_transfers')->where('from_business_id', $origen)->where('client_key', $clave)->value('id');
                if ($ya !== null) {
                    return ['id' => (int) $ya, 'repetido' => true];
                }
            }

            $filas = [];
            foreach ($lineas as $l) {
                $oferta = $this->oferta($origen, (int) $l['products_id'])
                    ?? throw new CantidadInvalida('Uno de los productos no está en esta tienda.');
                $this->mismaUnidad($oferta, $this->oferta($destino, (int) $l['products_id']));
                $cantidad = $this->inventario->enLaV3($oferta, (float) $l['cantidad']);
                if ($cantidad <= 0) {
                    throw new CantidadInvalida('Cada producto necesita una cantidad mayor que cero.');
                }
                $costo = $oferta->costoDeLaVenta();
                $filas[] = [$oferta, $cantidad, $costo === null ? null : (float) $costo];
            }

            $id = (int) DB::table('inventory_transfers')->insertGetId([
                'from_business_id' => $origen, 'to_business_id' => $destino, 'status' => 'enviado',
                'notes' => $nota, 'client_key' => $clave, 'created_by' => $autor, 'created_at' => now(),
            ]);

            foreach ($filas as [$oferta, $cantidad, $costo]) {
                $item = (int) DB::table('inventory_transfer_items')->insertGetId([
                    'transfer_id' => $id, 'product_id' => $oferta->product_id, 'quantity' => $cantidad, 'unit_cost' => $costo,
                ]);
                $this->inventario->registrar($oferta, 'adjustment_out', -$cantidad, "traslado:{$id}:{$item}:sale", $autor,
                    $nota ?? 'Traslado enviado', 'traslado', $costo);
            }

            return ['id' => $id, 'repetido' => false];
        });
    }

    // Se puede recibir menos de lo enviado: la diferencia queda como faltante del traslado.
    /**
     * @param  array<int, float>|null  $cantidades  renglón => cantidad recibida; null es todo lo enviado
     * @return array{repetido: bool}
     */
    public function recibir(int $negocioId, int $id, ?array $cantidades, int $autor): array
    {
        return DB::transaction(function () use ($negocioId, $id, $cantidades, $autor) {
            $t = $this->bloquear($negocioId, $id);
            if ((int) $t->to_business_id !== $negocioId) {
                throw new RuntimeException('solo_destino');
            }
            if (! $this->negocios->administra($autor, (int) $t->to_business_id)) {
                throw new RuntimeException('no_es_tuya');
            }
            if ($t->status === 'recibido') {
                return ['repetido' => true];
            }
            if ($t->status !== 'enviado') {
                throw new RuntimeException('traslado_cerrado');
            }

            $items = DB::table('inventory_transfer_items')->where('transfer_id', $id)->orderBy('id')->get();
            foreach ($items as $item) {
                $origen = $this->oferta((int) $t->from_business_id, (int) $item->product_id);
                $destino = $this->oferta($negocioId, (int) $item->product_id) ?? $this->copiar($origen, $negocioId);
                $this->mismaUnidad($origen, $destino);

                $llega = $cantidades === null ? (float) $item->quantity
                    : $this->inventario->enLaV3($destino, (float) ($cantidades[(int) $item->id] ?? 0));
                $llega = min($llega, (float) $item->quantity);
                DB::table('inventory_transfer_items')->where('id', $item->id)->update(['received_quantity' => $llega]);

                if ($llega > 0) {
                    $costo = $item->unit_cost === null ? null : (float) $item->unit_cost;
                    $this->inventario->promediar($destino, $llega, $costo);
                    $this->inventario->registrar($destino, 'adjustment_in', $llega, "traslado:{$id}:{$item->id}:entra", $autor,
                        'Traslado recibido', 'traslado', $costo);
                }
            }

            DB::table('inventory_transfers')->where('id', $id)
                ->update(['status' => 'recibido', 'received_by' => $autor, 'received_at' => now()]);

            return ['repetido' => false];
        });
    }

    // Solo mientras va en camino: lo enviado vuelve entero al origen.
    /** @return array{repetido: bool} */
    public function cancelar(int $negocioId, int $id, int $autor): array
    {
        return DB::transaction(function () use ($negocioId, $id, $autor) {
            $t = $this->bloquear($negocioId, $id);
            if (! $this->negocios->administra($autor, (int) $t->from_business_id)) {
                throw new RuntimeException('no_es_tuya');
            }
            if ($t->status === 'cancelado') {
                return ['repetido' => true];
            }
            if ($t->status !== 'enviado') {
                throw new RuntimeException('traslado_cerrado');
            }

            foreach (DB::table('inventory_transfer_items')->where('transfer_id', $id)->get() as $item) {
                $origen = $this->oferta((int) $t->from_business_id, (int) $item->product_id);
                $costo = $item->unit_cost === null ? null : (float) $item->unit_cost;
                $this->inventario->promediar($origen, (float) $item->quantity, $costo);
                $this->inventario->registrar($origen, 'adjustment_in', (float) $item->quantity, "traslado:{$id}:{$item->id}:vuelve",
                    $autor, 'Traslado cancelado', 'traslado', $costo);
            }

            DB::table('inventory_transfers')->where('id', $id)
                ->update(['status' => 'cancelado', 'cancelled_by' => $autor, 'cancelled_at' => now()]);

            return ['repetido' => false];
        });
    }

    private function bloquear(int $negocioId, int $id): object
    {
        $t = DB::table('inventory_transfers')->where('id', $id)
            ->where(fn ($q) => $q->where('from_business_id', $negocioId)->orWhere('to_business_id', $negocioId))
            ->lockForUpdate()->first();

        return $t ?? throw new RuntimeException('no_existe');
    }

    private function oferta(int $negocioId, int $productoId): ?ProductBusiness
    {
        return ProductBusiness::where('business_id', $negocioId)->where('product_id', $productoId)->first();
    }

    // Las existencias no se convierten entre medidas: libras con libras, unidades con unidades.
    private function mismaUnidad(?ProductBusiness $origen, ?ProductBusiness $destino): void
    {
        if ($origen === null) {
            throw new CantidadInvalida('Uno de los productos ya no está en la tienda de origen.');
        }
        if ($destino !== null && ($destino->unidadEnLaV3() !== $origen->unidadEnLaV3() || $destino->display_unit !== $origen->display_unit)) {
            throw new CantidadInvalida('Uno de los productos se vende de otra forma en la tienda destino. Iguálalo antes de trasladarlo.');
        }
    }

    // Si el destino no lo tenía, nace apagado y con el precio del origen, para que el dueño lo revise.
    private function copiar(?ProductBusiness $origen, int $destino): ProductBusiness
    {
        if ($origen === null) {
            throw new CantidadInvalida('Uno de los productos ya no está en la tienda de origen.');
        }

        $id = (int) DB::table('business_products')->insertGetId([
            'business_id' => $destino, 'product_id' => $origen->product_id, 'category_id' => $origen->category_id,
            'price' => $origen->getRawOriginal('price'), 'sale_unit' => $origen->unidadEnLaV3(), 'display_unit' => $origen->display_unit,
            'min_qty' => $origen->getRawOriginal('min_qty'), 'step_qty' => $origen->getRawOriginal('step_qty'),
            'allows_value_based_sale' => $origen->allows_value_based_sale, 'unit_cost' => $origen->getRawOriginal('unit_cost'),
            'is_active' => false, 'currency' => DB::table('businesses')->where('id', $destino)->value('currency'),
        ]);

        return ProductBusiness::findOrFail($id);
    }
}
