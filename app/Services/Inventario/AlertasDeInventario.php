<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Services\Avisos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Facades\DB;

// Un solo resumen por tienda y por mañana; solo cuenta lo que tuvo existencias cargadas alguna vez.
final class AlertasDeInventario
{
    public function __construct(private readonly AjustesDeInventario $ajustes) {}

    // «En negativo» se ve siempre (vendió más de lo registrado); al celular solo va con las de stock.
    /** @return array{bajos: list<array<string, mixed>>, por_vencer: list<array<string, mixed>>, negativos: list<array<string, mixed>>, traslados_por_recibir: int} */
    public function de(int $negocioId): array
    {
        $a = $this->ajustes->de($negocioId);
        $negativos = $this->negativos($negocioId);
        $enNegativo = array_column($negativos, 'business_product_id');
        $bajos = $a['low_stock_alerts'] ? $this->bajos($negocioId, $a['default_min_stock']) : [];

        return [
            'bajos' => array_values(array_filter($bajos, fn ($b) => ! in_array($b['business_product_id'], $enNegativo, true))),
            'por_vencer' => $a['expiry_alerts'] ? $this->porVencer($negocioId, $a['expiry_days']) : [],
            'negativos' => $negativos,
            'traslados_por_recibir' => DB::table('inventory_transfers')->where('to_business_id', $negocioId)->where('status', 'enviado')->count(),
        ];
    }

    // Lo llama `inventario:avisar`: avisa lo nuevo y olvida lo que ya se repuso para avisarlo otra vez.
    public function avisarA(int $negocioId): int
    {
        $hoy = $this->de($negocioId);
        $negativos = $this->ajustes->de($negocioId)['low_stock_alerts'] ? $hoy['negativos'] : [];
        $vivos = ['bajo' => array_column($hoy['bajos'], 'business_product_id'), 'vence' => array_column($hoy['por_vencer'], 'business_product_id'),
            'negativo' => array_column($negativos, 'business_product_id')];
        $nuevos = ['bajo' => [], 'vence' => [], 'negativo' => []];

        foreach ($vivos as $clase => $ids) {
            $ofertasDeLaTienda = DB::table('business_products')->where('business_id', $negocioId)->select('id');
            DB::table('inventory_alerts_sent')->where('kind', $clase)->whereIn('business_product_id', $ofertasDeLaTienda)
                ->when($ids !== [], fn ($q) => $q->whereNotIn('business_product_id', $ids))->delete();
            $ya = DB::table('inventory_alerts_sent')->where('kind', $clase)->whereIn('business_product_id', $ids)
                ->pluck('business_product_id')->map(fn ($id) => (int) $id)->all();
            $nuevos[$clase] = array_values(array_diff($ids, $ya));
        }

        $total = count($nuevos['bajo']) + count($nuevos['vence']) + count($nuevos['negativo']);
        if ($total === 0) {
            return 0;
        }

        $mensaje = self::frase(count($nuevos['bajo']), count($nuevos['vence']), count($nuevos['negativo']));
        foreach (DuenosDeLaTienda::de($negocioId) as $dueno) {
            Avisos::para($dueno, 'inventario_resumen', $mensaje, ['business_id' => $negocioId]);
        }
        foreach ($nuevos as $clase => $ids) {
            DB::table('inventory_alerts_sent')->insertOrIgnore(array_map(fn ($id) => ['business_product_id' => $id, 'kind' => $clase], $ids));
        }

        return $total;
    }

    public static function frase(int $bajos, int $vencen, int $negativos = 0): string
    {
        $partes = array_filter([
            $negativos > 0 ? ($negativos === 1 ? '1 producto tiene stock negativo' : "{$negativos} productos tienen stock negativo") : null,
            $bajos > 0 ? ($bajos === 1 ? '1 producto se está acabando' : "{$bajos} productos se están acabando") : null,
            $vencen > 0 ? ($vencen === 1 ? '1 está por vencer' : "{$vencen} están por vencer") : null,
        ]);

        $ultima = array_pop($partes);
        $texto = $partes === [] ? $ultima : implode(', ', $partes).' y '.$ultima;

        return ucfirst((string) $texto).'. Revísalos en Inventario.';
    }

    // Vendió más de lo registrado: toca hacer una compra o un conteo.
    /** @return list<array<string, mixed>> */
    private function negativos(int $negocioId): array
    {
        return DB::table('v_inventory_availability as a')
            ->join('business_products as bp', 'bp.id', '=', 'a.business_product_id')
            ->where('a.business_id', $negocioId)->where('bp.is_active', true)->where('a.on_hand', '<', 0)
            ->orderBy('a.on_hand')
            ->get(['a.business_product_id', 'a.product_id', 'a.product_name', 'a.on_hand', 'bp.display_unit'])
            ->map(fn ($f) => [
                'business_product_id' => (int) $f->business_product_id, 'products_id' => (int) $f->product_id,
                'name' => $f->product_name, 'quedan' => round((float) $f->on_hand / UnidadDeVenta::factor($f->display_unit), 3),
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function bajos(int $negocioId, int $minimoGeneral): array
    {
        $filas = DB::table('v_inventory_availability as a')
            ->join('business_products as bp', 'bp.id', '=', 'a.business_product_id')
            ->where('a.business_id', $negocioId)->where('bp.is_active', true)
            ->get(['a.business_product_id', 'a.product_id', 'a.product_name', 'a.sellable_available', 'bp.min_stock', 'bp.sale_unit', 'bp.display_unit']);

        $bajos = [];
        foreach ($filas as $f) {
            $factor = UnidadDeVenta::factor($f->display_unit);
            // Lo que se vende al peso solo avisa con mínimo propio: «5» no dice nada en gramos.
            if ($f->sale_unit !== 'unit' && $f->min_stock === null) {
                continue;
            }
            $minimo = $f->min_stock !== null ? (float) $f->min_stock : (float) $minimoGeneral;
            $quedan = round((float) $f->sellable_available / $factor, 3);
            if ($quedan <= $minimo) {
                $bajos[] = [
                    'business_product_id' => (int) $f->business_product_id, 'products_id' => (int) $f->product_id,
                    'name' => $f->product_name, 'quedan' => $quedan, 'minimo' => $minimo,
                ];
            }
        }
        usort($bajos, fn ($x, $y) => $x['quedan'] <=> $y['quedan']);

        return $bajos;
    }

    // Un renglón por lote; las cifras del inventario cuentan con esta misma lista.
    /** @return list<array<string, mixed>> */
    public function porVencer(int $negocioId, int $dias): array
    {
        return DB::table('v_inventory_batch_balances as l')
            ->join('business_products as bp', 'bp.id', '=', 'l.business_product_id')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->where('bp.business_id', $negocioId)->where('l.on_hand', '>', 0)
            ->whereNotNull('l.expiration_date')->where('l.expiration_date', '<=', now()->addDays($dias)->toDateString())
            ->orderBy('l.expiration_date')
            ->get(['l.business_product_id', 'bp.product_id', 'p.name', 'l.expiration_date'])
            ->map(fn ($f) => [
                'business_product_id' => (int) $f->business_product_id, 'products_id' => (int) $f->product_id,
                'name' => $f->name, 'vence' => (string) $f->expiration_date,
                'vencido' => $f->expiration_date < now()->toDateString(),
            ])->values()->all();
    }
}
