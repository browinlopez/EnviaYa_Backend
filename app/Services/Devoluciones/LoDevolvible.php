<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Models\Order\OrdersSales;
use App\Models\Payment\PaymentRefund;
use App\Queries\DevueltoPorVenta;
use App\Services\CreditoDeTienda;
use App\Support\Pesos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Lo que el panel ve de una venta para devolverla y lo que contesta cuando ya se devolvió.
class LoDevolvible
{
    private const FORMAS = [1 => 'efectivo', 2 => 'tarjeta', 3 => 'tarjeta', 4 => 'transferencia', 5 => 'qr', 6 => 'nequi',
        CreditoDeTienda::METODO => 'fiado', 8 => 'datafono', SaldoAFavor::METODO => 'saldo_a_favor'];

    public function __construct(private readonly CuentaDeLaDevolucion $cuenta, private readonly MismoDia $mismoDia) {}

    /**
     * @param  list<string>  $destinos
     * @return array<string, mixed>
     */
    public function de(OrdersSales $venta, array $destinos, string $porDefecto): array
    {
        $cifras = $this->cuenta->venta($venta);
        $devuelto = DevueltoPorVenta::de([(int) $venta->id])[(int) $venta->id] ?? ['plata' => 0.0, 'saldo' => 0.0];
        $porLinea = DevueltoPorVenta::porLinea((int) $venta->id);
        $porQueNo = $this->mismoDia->porQueNo($venta);

        return [
            'venta_id' => (int) $venta->id,
            'se_puede' => $porQueNo === null,
            'por_que' => $porQueNo,
            // Decisión del dueño: el valor de la venta solo cambia si salió plata, no con saldo a favor.
            'devuelto_plata' => $devuelto['plata'],
            'devuelto_saldo' => $devuelto['saldo'],
            'total_despues' => round(max(0.0, $cifras->total - $devuelto['plata']), 2),
            'canal' => $venta->channel === 'pos' ? 'mostrador' : 'pedido',
            'total' => round($cifras->total, 2),
            'cobrado' => $cifras->cobrado,
            'devuelto' => $cifras->devuelto,
            'por_devolver' => round(max(0.0, $cifras->cobrado - $cifras->devuelto), 2),
            'forma_de_pago' => self::FORMAS[$cifras->metodo] ?? 'otra',
            'destinos' => $destinos,
            'destino_por_defecto' => $porDefecto,
            'lineas' => $this->cuenta->lineas((int) $venta->id)->map(fn ($l) => [
                'linea_id' => (int) $l->id,
                'products_id' => (int) $l->product_id,
                'nombre' => (string) $l->product_name,
                // En lo que vende la tienda: «libra» y libras, no los gramos de la V3.
                'sale_unit' => $l->unidad,
                'vendida' => round((float) $l->quantity / $l->factor, 3),
                'devuelta' => round((float) $l->devuelta / $l->factor, 3),
                'devolvible' => round($l->devolvible / $l->factor, 3),
                'valor_linea' => round((float) $l->line_total, 2),
                'devuelta_plata' => round(($porLinea[(int) $l->id]['plata'] ?? 0.0) / $l->factor, 3),
                'devuelta_saldo' => round(($porLinea[(int) $l->id]['saldo'] ?? 0.0) / $l->factor, 3),
                'cambiada' => round(($porLinea[(int) $l->id]['cambiada'] ?? 0.0) / $l->factor, 3),
            ])->values()->all(),
            'devoluciones' => $this->historial((int) $venta->id),
        ];
    }

    /**
     * @param  array{id: int, venta_id: int, monto: float, destino: string, estado: string, plan: array<string, mixed>}  $hecho
     * @return array<string, mixed>
     */
    public function respuesta(array $hecho, ?float $saldo, ?string $comoVa = null): array
    {
        $comoVa ??= $this->comoVa($hecho['id'], $hecho['destino']);

        return [
            'devolucion_id' => $hecho['id'],
            'venta_id' => $hecho['venta_id'],
            'monto' => $hecho['monto'],
            'destino' => $hecho['destino'],
            'estado' => $hecho['estado'] === 'completed' ? 'hecha' : 'plata_en_camino',
            'como_va' => $comoVa,
            'texto' => self::texto($comoVa, $hecho['monto']),
            'comision_devuelta' => $hecho['plan']['comision_devuelta'],
            'lineas' => array_map(fn (array $l) => [
                'linea_id' => (int) $l['linea']->id,
                'nombre' => (string) $l['linea']->product_name,
                'cantidad' => $l['cantidad'],
                'al_estante' => $l['al_estante'],
                'valor' => $l['valor'],
            ], $hecho['plan']['lineas']),
            'saldo_a_favor' => $saldo,
        ];
    }

    // Por dónde va la plata de una devolución, con las palabras del panel.
    public function comoVa(int $devolucionId, string $destino): string
    {
        return $this->comoVaCon(self::reembolsosDe([$devolucionId])->get($devolucionId, collect()), $destino);
    }

    /**
     * Los reembolsos de varias devoluciones en una consulta, por devolución y en el orden en que se hicieron.
     *
     * @param  list<int>  $devoluciones
     * @return Collection<int, Collection<int, object>>
     */
    public static function reembolsosDe(array $devoluciones): Collection
    {
        return $devoluciones === [] ? collect() : DB::table('payment_refunds')->whereIn('return_id', $devoluciones)
            ->orderBy('id')->get(['return_id', 'status', 'provider_refund_id'])->groupBy(fn ($r) => (int) $r->return_id);
    }

    /** @param  Collection<int, object>  $refunds  los de `reembolsosDe()` para esta devolución */
    public function comoVaCon(Collection $refunds, string $destino): string
    {
        $marca = (string) ($refunds->first()->provider_refund_id ?? '');

        return match (true) {
            $destino === RegistroDeLaDevolucion::SALDO => 'en_saldo',
            $destino === RegistroDeLaDevolucion::EFECTIVO => 'devuelta_en_caja',
            str_starts_with($marca, RegistroDeLaDevolucion::POR_FIADO) => 'rebajada_del_fiado',
            str_starts_with($marca, RegistroDeLaDevolucion::POR_LA_TIENDA) => $refunds->contains('status', 'pending')
                ? 'por_transferir_tienda' : 'devuelta',
            $refunds->contains('status', 'failed') => 'rechazada',
            $refunds->contains(fn ($r) => $r->status === 'pending' && $r->provider_refund_id === null) => 'por_hacer_a_mano',
            $refunds->contains('status', 'pending') => 'solicitada',
            str_starts_with($marca, PaymentRefund::PREFIJO_ANULACION) => 'anulada',
            default => 'devuelta',
        };
    }

    public static function texto(string $comoVa, float $monto): string
    {
        $plata = Pesos::texto($monto);

        return match ($comoVa) {
            'en_saldo' => "Quedaron {$plata} de saldo a favor del cliente en tu tienda.",
            'devuelta_en_caja' => "Entrégale {$plata} en efectivo: ya salieron de la caja.",
            'rebajada_del_fiado' => "Le bajamos {$plata} a lo que el cliente te debe.",
            'por_transferir_tienda' => "Transfiérele {$plata} al cliente.",
            'por_hacer_a_mano' => "Quedan {$plata} por devolver por transferencia. VeciPa'Ya la hace y la marca hecha.",
            'solicitada' => "Le pedimos a Bold devolver {$plata} a la tarjeta del cliente.",
            'anulada' => "Bold anuló el cobro de {$plata}.",
            'rechazada' => "Bold no aceptó devolver {$plata}. VeciPa'Ya la va a revisar.",
            default => "Se le devolvieron {$plata} al cliente.",
        };
    }

    /** @return list<array<string, mixed>> */
    private function historial(int $ventaId): array
    {
        return DB::table('returns')->where('sale_id', $ventaId)->whereIn('status', CuentaDeLaDevolucion::HECHAS)->orderBy('id')
            ->get(['id', 'amount', 'destination', 'reason', 'status', 'created_at'])
            ->map(fn ($r) => [
                'devolucion_id' => (int) $r->id,
                'monto' => round((float) $r->amount, 2),
                'destino' => $r->destination,
                'motivo' => $r->reason,
                'estado' => $r->status === 'completed' ? 'hecha' : 'plata_en_camino',
                'como_va' => $this->comoVa((int) $r->id, (string) $r->destination),
                'fecha' => Carbon::parse($r->created_at)->toIso8601String(),
            ])->values()->all();
    }
}
