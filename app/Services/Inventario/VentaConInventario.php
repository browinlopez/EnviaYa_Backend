<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Models\Product\ProductBusiness;
use App\Services\Negocios\ModulosDeLaTienda;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Con inventario la app y el chat no piden lo agotado; el Mostrador y lo no llevado no se frenan.
final class VentaConInventario
{
    // Con el módulo de inventario apagado no hay cómo llevar existencias: no frena nada.
    public function activa(int $negocioId): bool
    {
        return (bool) DB::table('businesses')->where('id', $negocioId)->value('sells_with_inventory')
            && ! ModulosDeLaTienda::apagado($negocioId, 'inventario');
    }

    public function cambiar(int $negocioId, bool $conInventario): void
    {
        DB::table('businesses')->where('id', $negocioId)->update(['sells_with_inventory' => $conInventario]);
    }

    // Lo que queda para pedir, en la unidad de la app; null si la tienda no lo frena.
    public static function disponible(ProductBusiness $oferta): ?float
    {
        // Sin fila de saldo la tienda no lo lleva por inventario.
        if ($oferta->disponibilidad === null) {
            return null;
        }

        return max(0.0, UnidadDeVenta::esPeso($oferta->sale_unit) ? (float) $oferta->stock_weight : (float) $oferta->amount);
    }

    // Al peso pedido por plata solo se mira si quedó algo: el peso exacto sale al pesar.
    /**
     * @param  iterable<array<string, mixed>>  $lineas
     * @param  Collection<int, ProductBusiness>|null  $surtido  producto => oferta; sin él se busca
     * @return array{product_id: int, nombre: string, disponible: float, message: string}|null
     */
    public function faltante(int $negocioId, iterable $lineas, ?Collection $surtido = null): ?array
    {
        if (! $this->activa($negocioId)) {
            return null;
        }

        $lineas = collect($lineas)->values();
        $surtido ??= ProductBusiness::with('product')->where('business_id', $negocioId)
            ->whereIn('product_id', $lineas->pluck('product_id')->map(fn ($id) => (int) $id)->all())
            ->get()->keyBy('product_id');

        foreach ($lineas as $linea) {
            $oferta = $surtido[(int) ($linea['product_id'] ?? 0)] ?? null;
            $hay = $oferta === null ? null : self::disponible($oferta);

            if ($hay === null) {
                continue;
            }

            $pide = $this->cantidad($linea, $oferta);

            if ($hay <= 0 || ($pide !== null && $pide > $hay + 0.0005)) {
                $nombre = (string) ($oferta->product->name ?? 'Un producto');

                return [
                    'product_id' => (int) $oferta->product_id,
                    'nombre' => $nombre,
                    'disponible' => $hay,
                    'message' => self::mensaje($nombre, $hay, $oferta),
                ];
            }
        }

        return null;
    }

    public static function mensaje(string $nombre, float $hay, ProductBusiness $oferta): string
    {
        if ($hay <= 0) {
            return "{$nombre} se agotó.";
        }

        $unidad = UnidadDeVenta::esPeso($oferta->sale_unit) ? ' '.$oferta->sale_unit : '';
        $cuanto = rtrim(rtrim(number_format($hay, 3, ',', '.'), '0'), ',');

        return "De {$nombre} solo quedan {$cuanto}{$unidad}. Baja la cantidad.";
    }

    /** @param  array<string, mixed>  $linea */
    private function cantidad(array $linea, ProductBusiness $oferta): ?float
    {
        if (! UnidadDeVenta::esPeso($oferta->sale_unit)) {
            return (float) ($linea['amount'] ?? $linea['quantity'] ?? 0);
        }

        if (($linea['pedido_por'] ?? null) === 'valor') {
            return null;
        }

        // Al peso sin `pedido_por` la tarjeta trae el peso en `quantity`, como la app.
        return (float) ($linea['requested_qty'] ?? $linea['quantity'] ?? 0);
    }
}
