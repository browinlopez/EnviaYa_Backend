<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\CashDeposit;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Payment\Payment;
use App\Queries\VentasDelNegocio;
use App\Services\Ventas\ArqueoDeCaja;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * EL CIERRE DEL DÍA: la caja de la tienda, no su ganancia.
 *
 * Pedido por pedido: lo que valen los productos, lo que puso VeciPa'Ya (bono de
 * bienvenida y sus cupones), lo que pagó el cliente y con qué. Después, el
 * efectivo que debe haber en la caja, lo que entró por QR y la cuenta con
 * VeciPa'Ya:
 *
 *   Lo que vendiste − comisión = te corresponde
 *   te corresponde − lo que ya tienes en efectivo (y lo fiado) = VeciPa'Ya te liquida
 *
 * «Te liquida» sale de `LiquidacionService::netoParaLaTienda` y
 * `efectivoCobradoEnLaTienda`, lo mismo que arma el corte de la tienda.
 * El costo de los productos y los gastos no van aquí: son de «Cuánto te queda».
 */
class CierreDelDia
{
    public function __construct(private readonly ArqueoDeCaja $caja) {}

    /** @return array<string, mixed> */
    public function de(int $negocio, CarbonInterface $dia): array
    {
        $desde = CarbonImmutable::instance($dia)->startOfDay();
        $hasta = $desde->endOfDay();

        $filas = VentasDelNegocio::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->leftJoin('payments as pv', 'pv.id', '=', DB::raw(Payment::vigenteSql('sales.id')))
            ->orderBy('sales.id')
            ->get([
                'sales.id', 'sales.channel', 'sales.fulfillment_type', 'sales.subtotal', 'sales.total',
                'sales.platform_fee', 'sales.delivery_subsidy', 'pv.payment_method_id as methods_id',
                DB::raw(DescuentoDeLaVenta::DE_LA_TIENDA_SQL.' as discount_business'),
                DB::raw(VentasDelNegocio::BONO_SQL.' as bono'),
                DB::raw(VentasDelNegocio::OTROS_DE_VECIPAYA_SQL.' as otros'),
            ]);

        $pedidos = $filas->map(function ($v) {
            $valor = round((float) $v->subtotal - (float) $v->discount_business, 2);
            $puso = round((float) $v->bono + (float) $v->otros, 2);

            return [
                'order_id' => (int) $v->id,
                // Lo que valen los productos para la tienda (ya sin sus promociones).
                'valor' => $valor,
                'puso_vecipaya' => $puso,
                'bono_bienvenida' => round((float) $v->bono, 2),
                'pagado' => round($valor - $puso, 2),
                'forma' => self::forma((int) $v->methods_id),
                'recogido' => $v->fulfillment_type === 'pickup',
            ];
        });

        $mostrador = $this->mostrador($negocio, $desde, $hasta);

        $porForma = [];
        foreach (['efectivo', 'qr', 'en_linea', 'fiado'] as $f) {
            $de = $pedidos->where('forma', $f);
            $porForma[$f] = ['total' => round((float) $de->sum('pagado'), 2), 'pedidos' => $de->pluck('order_id')->values()->all()];
        }

        $valorPedidos = round((float) $pedidos->sum('valor'), 2);
        $ventas = round($valorPedidos + $mostrador['total'], 2);
        $comisionApp = round((float) $filas->sum('platform_fee'), 2);
        $comision = round($comisionApp + $mostrador['comision'], 2);
        $efectivoPedidos = $porForma['efectivo']['total'];
        $enEfectivo = round($efectivoPedidos + $mostrador['efectivo'], 2);
        $teCorresponde = round($ventas - $comision, 2);

        // El mismo cálculo del corte: lo que le toca por cada venta menos el efectivo que ya es suyo.
        $neto = (float) $filas->sum(fn ($v) => LiquidacionService::netoParaLaTienda($v)) + $mostrador['neto_qr'];
        $teLiquida = round($neto - $efectivoPedidos, 2);

        $efectivo = app(CustodiaDeEfectivo::class);
        $recibido = $this->recibidoDeDomiciliarios($negocio, $desde, $hasta);
        $enTienda = round((float) $filas->sum(fn ($v) => LiquidacionService::efectivoCobradoEnLaTienda($v)), 2);
        $estadoCaja = $this->caja->estado($negocio);
        $base = (float) ($estadoCaja['base'] ?? 0);

        $conDomicilioGratis = $filas->filter(fn ($v) => (float) $v->delivery_subsidy > 0);

        return [
            'fecha' => $desde->toDateString(),
            'pedidos_entregados' => $pedidos->count(),
            'pedidos' => $pedidos->values()->all(),
            'mostrador' => $mostrador,
            'ventas' => $ventas,
            'valor_pedidos' => $valorPedidos,
            'puso_vecipaya' => round((float) $pedidos->sum('puso_vecipaya'), 2),
            'bono_bienvenida' => round((float) $pedidos->sum('bono_bienvenida'), 2),
            'pagado_por_clientes' => round((float) $pedidos->sum('pagado'), 2),
            'por_forma' => $porForma,
            'caja' => [
                // La base con que abrió la caja del mostrador, si la abrió hoy.
                'base' => round($base, 2),
                'pedidos_recogidos' => $enTienda,
                'recibido_de_domiciliarios' => $recibido,
                'mostrador_efectivo' => $mostrador['efectivo'],
                'debes_tener' => round($base + $enTienda + $recibido + $mostrador['efectivo'], 2),
                'pendiente_domiciliarios' => round((float) $this->pendiente($efectivo, $negocio), 2),
            ],
            'fuera_de_caja' => round($porForma['qr']['total'] + $porForma['en_linea']['total'] + $mostrador['qr'], 2),
            'comision' => $comision,
            // El porcentaje congelado en los pedidos; sin pedidos, el del ajuste de hoy.
            'comision_porcentaje' => $valorPedidos > 0
                ? round($comisionApp / $valorPedidos * 100, 2)
                : round((float) Ajustes::valor('operacion.comision_plataforma') * 100, 2),
            'te_corresponde' => $teCorresponde,
            'ya_en_efectivo' => $enEfectivo,
            'fiado' => $porForma['fiado']['total'],
            'te_liquida' => $teLiquida,
            'domicilios_gratis' => [
                'pedidos' => $conDomicilioGratis->count(),
                'total' => round((float) $conDomicilioGratis->sum('delivery_subsidy'), 2),
            ],
        ];
    }

    private static function forma(int $metodo): string
    {
        return match (true) {
            $metodo === 1 => 'efectivo',
            $metodo === PagoEnLinea::QR => 'qr',
            $metodo === CreditoDeTienda::METODO => 'fiado',
            default => 'en_linea',
        };
    }

    /** @return array{ventas: int, total: float, efectivo: float, qr: float, comision: float, neto_qr: float} */
    private function mostrador(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $filas = VentasDelNegocio::delMostrador($negocio, $desde, $hasta)
            ->leftJoin('payments as p', fn ($j) => $j->on('p.sale_id', '=', 'sales.id')->where('p.status', 'succeeded'))
            ->get(['sales.id', 'sales.channel', 'sales.total', 'p.payment_method_id as methods_id', 'p.gateway_fee']);

        $efectivo = $filas->filter(fn ($v) => $v->methods_id === null || (int) $v->methods_id === 1);
        // Solo el QR del mostrador pasa por el corte: el efectivo y la transferencia ya son de la tienda.
        $qr = $filas->filter(fn ($v) => (int) $v->methods_id === PagoEnLinea::QR);

        return [
            'ventas' => $filas->count(),
            'total' => round((float) $filas->sum('total'), 2),
            'efectivo' => round((float) $efectivo->sum('total'), 2),
            'qr' => round((float) $filas->sum('total') - (float) $efectivo->sum('total'), 2),
            'comision' => round((float) $filas->sum('gateway_fee'), 2),
            'neto_qr' => round((float) $qr->sum(fn ($v) => LiquidacionService::netoParaLaTienda($v)), 2),
        ];
    }

    private function recibidoDeDomiciliarios(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta): float
    {
        return round((float) DB::table('cash_deposits')
            ->where('business_id', $negocio)
            ->where('channel', CashDeposit::MOSTRADOR)
            ->where('status', CashDeposit::CONFIRMADA)
            ->whereBetween('confirmed_at', [$desde, $hasta])
            ->sum('amount'), 2);
    }

    private function pendiente(CustodiaDeEfectivo $efectivo, int $negocio): float
    {
        $ids = DB::table('business_couriers')->where('business_id', $negocio)->where('status', 1)
            ->pluck('courier_id')->map(fn ($id) => (int) $id)->all();

        return (float) array_sum($efectivo->pendientesConLaTienda($negocio, $ids));
    }
}
