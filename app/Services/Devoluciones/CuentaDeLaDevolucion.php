<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Services\PagoEnLinea;
use App\Support\Pesos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Las cifras de una devolución, sin escribir nada: el panel ve lo mismo que después se guarda.
class CuentaDeLaDevolucion
{
    // Las devoluciones que cuentan: la base tampoco deja devolver dos veces lo mismo con estas.
    public const VIVAS = ['requested', 'approved', 'completed'];

    // Las que ya movieron plata o inventario: entran al Cierre, a Cuánto te queda y al corte.
    public const HECHAS = ['approved', 'completed'];

    // El producto dañado o equivocado es culpa de la tienda: la comisión de Bold la paga ella.
    public const MOTIVOS_DE_LA_TIENDA = ['danado', 'equivocado', 'vencido'];

    /** @return Collection<int|string, \stdClass> las líneas con lo vendido, lo devuelto y lo que aún se puede */
    public function lineas(int $ventaId): Collection
    {
        $devuelta = DB::table('return_items as i')->join('returns as r', 'r.id', '=', 'i.return_id')
            ->whereColumn('i.sale_item_id', 'l.id')->whereIn('r.status', self::VIVAS)->selectRaw('coalesce(sum(i.quantity), 0)');
        // Lo que salió del estante por esta línea y no ha vuelto: el tope de lo que puede volver.
        $delEstante = DB::table('inventory_movements as m')->whereColumn('m.sale_item_id', 'l.id')
            ->whereIn('m.movement_type', ['sale', 'return_in'])->selectRaw('coalesce(-sum(m.quantity_delta), 0)');

        return DB::table('sale_items as l')->where('l.sale_id', $ventaId)->orderBy('l.id')
            ->leftJoin('business_products as bp', 'bp.id', '=', 'l.business_product_id')
            ->select(['l.id', 'l.product_id', 'l.business_product_id', 'l.product_name', 'l.sale_unit', 'l.quantity',
                'l.unit_price', 'l.unit_cost', 'l.line_total', 'l.requested_by_unit', 'bp.display_unit'])
            ->selectSub($devuelta, 'devuelta')->selectSub($delEstante, 'del_estante')
            ->get()->map(function ($l) {
                $l->devolvible = round(max(0.0, (float) $l->quantity - (float) $l->devuelta), 3);
                // El tendero devuelve en lo que vende: libras y unidades, no los gramos que guarda la V3.
                $l->unidad = UnidadDeVenta::deLaV3((string) $l->sale_unit, $l->display_unit);
                $l->factor = UnidadDeVenta::factor($l->display_unit);

                return $l;
            })->keyBy('id');
    }

    // «1,5 libras», «3»: lo que queda por devolver, con las palabras de quien vende.
    public static function enLoQueVende(float $base, object $linea): string
    {
        $n = $base / max(1, (int) ($linea->factor ?? 1));

        return ($linea->unidad ?? UnidadDeVenta::UNIDAD) === UnidadDeVenta::UNIDAD
            ? rtrim(rtrim(number_format($n, 3, ',', '.'), '0'), ',')
            : UnidadDeVenta::enPalabras($n, (string) $linea->unidad);
    }

    /** @return object{subtotal: float, discount: float, del_negocio: float, fee: float, total: float, cobrado: float, devuelto: float, metodo: int, proveedor: ?string, al_corte: bool} */
    public function venta(OrdersSales $venta): object
    {
        $cifras = DB::table('sales as s')->where('s.id', $venta->id)
            ->selectRaw('s.subtotal, s.discount, s.platform_fee, s.total, '.DescuentoDeLaVenta::pagadoPorSql('business', 's.id').' as del_negocio')
            ->first();
        $cobrado = (float) DB::table('payments')->where('sale_id', $venta->id)->where('status', 'succeeded')->sum('amount');
        $devuelto = (float) DB::table('payment_refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->where('p.sale_id', $venta->id)->whereIn('r.status', ['pending', 'succeeded'])->sum('r.amount');
        $pago = DB::table('payments')->where('sale_id', $venta->id)->where('status', 'succeeded')->orderByDesc('id')
            ->first(['payment_method_id', 'provider']);
        $metodo = (int) ($pago->payment_method_id ?? 0);
        $pedido = in_array($venta->channel, OrdersSales::CANALES_DE_PEDIDO, true);

        return (object) [
            'subtotal' => (float) $cifras->subtotal,
            'discount' => (float) $cifras->discount,
            'del_negocio' => (float) $cifras->del_negocio,
            'fee' => (float) $cifras->platform_fee,
            'total' => (float) $cifras->total,
            'cobrado' => round($cobrado, 2),
            'devuelto' => round($devuelto, 2),
            'metodo' => $metodo,
            'proveedor' => $pago->provider ?? null,
            // Lo mismo que mira el corte: los pedidos, y del Mostrador solo lo que cobró Bold.
            'al_corte' => $pedido || in_array($metodo, PagoEnLinea::DE_BOLD, true),
        ];
    }

    /**
     * @param  list<array{linea_id: int, cantidad: float, al_estante?: float|null}>  $pedidas
     * @return array{lineas: list<array{linea: object, cantidad: float, al_estante: float, valor: float}>, monto: float, tienda: float, comision_devuelta: float, costo_danado: float}
     */
    public function plan(OrdersSales $venta, array $pedidas, bool $danado): array
    {
        $lineas = $this->lineas((int) $venta->id);
        $cifras = $this->venta($venta);
        $plan = [];
        $valor = 0.0;
        $costoDanado = 0.0;

        foreach ($pedidas as $p) {
            $linea = $lineas->get((int) $p['linea_id']) ?? throw new DevolucionNoPermitida('Ese producto no es de esta venta.');
            // Llega en lo que ve el tendero (libras, unidades); la V3 guarda gramos.
            $cantidad = round((float) $p['cantidad'] * $linea->factor, 3);

            if ($cantidad <= 0 || $cantidad > (float) $linea->devolvible + 0.0005) {
                throw new DevolucionNoPermitida(sprintf('De «%s» solo se pueden devolver %s.', $linea->product_name,
                    self::enLoQueVende((float) $linea->devolvible, $linea)));
            }

            // Lo dañado no vuelve al estante si no se dice; y nunca más de lo que salió de él.
            $pedidoAlEstante = isset($p['al_estante']) ? (float) $p['al_estante'] * $linea->factor : ($danado ? 0.0 : $cantidad);
            $alEstante = round(min(max(0.0, (float) $pedidoAlEstante), $cantidad, max(0.0, (float) $linea->del_estante)), 3);
            $importe = round((float) $linea->line_total * $cantidad / (float) $linea->quantity, 2);
            $valor += $importe;
            $costoDanado += (float) ($linea->unit_cost ?? 0) * ($cantidad - $alEstante);
            $plan[] = ['linea' => $linea, 'cantidad' => $cantidad, 'al_estante' => $alEstante, 'valor' => $importe];
        }

        [$monto, $tienda] = $this->plata($venta, $cifras, $valor);

        return [
            'lineas' => $plan,
            'monto' => $monto,
            'tienda' => $tienda,
            'comision_devuelta' => $this->comisionDevuelta($venta, $cifras, $tienda),
            'costo_danado' => round($costoDanado, 2),
        ];
    }

    /** @return array{0: float, 1: float} lo del cliente (al 100) y lo que deja de recibir la tienda */
    private function plata(OrdersSales $venta, object $cifras, float $valor): array
    {
        $subtotal = max(0.01, $cifras->subtotal);
        // El cliente recibe lo que él pagó por eso: sin la parte del bono, el cupón o la promoción.
        $delCliente = $valor * max(0.0, 1 - $cifras->discount / $subtotal);
        $quedaPorDevolver = max(0.0, $cifras->cobrado - $cifras->devuelto);
        $monto = (float) min(Pesos::alCien($delCliente), $quedaPorDevolver);

        if ($monto <= 0) {
            throw new DevolucionNoPermitida('A esta venta ya no le queda plata por devolver.');
        }

        // En el Mostrador las promociones son de la tienda: lo que pierde es lo que devuelve.
        $tienda = $venta->channel === 'pos' ? $monto : round($valor * max(0.0, 1 - $cifras->del_negocio / $subtotal), 2);

        return [$monto, $tienda];
    }

    // El 1,5 % se recalcula sobre lo que quedó vendido; la tasa es la congelada en la venta.
    private function comisionDevuelta(OrdersSales $venta, object $cifras, float $tienda): float
    {
        $base = $venta->channel === 'pos' ? $cifras->total : $cifras->subtotal - $cifras->del_negocio;

        if ($cifras->fee <= 0 || $base <= 0) {
            return 0.0;
        }

        $antes = DB::table('returns')->where('sale_id', $venta->id)->whereIn('status', self::HECHAS)
            ->selectRaw('coalesce(sum(store_amount), 0) as tienda, coalesce(sum(platform_fee_back), 0) as devuelta')->first();
        $queda = max(0.0, $base - (float) $antes->tienda - $tienda);
        $nueva = round($queda * $cifras->fee / $base);

        return round(max(0.0, $cifras->fee - $nueva - (float) $antes->devuelta), 2);
    }
}
