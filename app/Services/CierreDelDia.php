<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\CashDeposit;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Payment\Payment;
use App\Queries\CifrasDeLaTienda;
use App\Queries\CobradoConDatafono;
use App\Queries\DevolucionesDeLaTienda;
use App\Queries\DevueltoPorVenta;
use App\Queries\VentasDelNegocio;
use App\Services\Devoluciones\DevolucionesDelPeriodo;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\Negocios\CierresDeLaTienda;
use App\Services\Ventas\ArqueoDeCaja;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

// La caja del día, no la ganancia: «te liquida» usa el mismo cálculo que el corte de la tienda.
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
                DB::raw(SaldoAFavor::pagadoSql('sales.id').' as pagado_con_saldo'),
            ]);

        $devueltos = DevueltoPorVenta::de($filas->pluck('id')->map(fn ($id) => (int) $id)->all());
        $pedidos = $filas->map(function ($v) use ($devueltos) {
            $valor = round((float) $v->subtotal - (float) $v->discount_business, 2);
            $puso = round((float) $v->bono + (float) $v->otros, 2);

            return [
                'order_id' => (int) $v->id,
                // Lo que valen los productos para la tienda (ya sin sus promociones).
                'valor' => $valor,
                'puso_vecipaya' => $puso,
                'bono_bienvenida' => round((float) $v->bono, 2),
                'pagado' => round($valor - $puso, 2),
                // Lo cobrado con domicilio y sin el saldo a favor: la base del corte para efectivo y fiado.
                'cobrado' => round((float) $v->total - (float) $v->pagado_con_saldo, 2),
                'pagado_con_saldo' => round((float) $v->pagado_con_saldo, 2),
                'forma' => self::forma((int) $v->methods_id),
                'recogido' => $v->fulfillment_type === 'pickup',
                // Lo devuelto de este pedido: la plata cambia su valor; el saldo a favor no.
                'devuelto_plata' => $devueltos[(int) $v->id]['plata'] ?? 0.0,
                'devuelto_saldo' => $devueltos[(int) $v->id]['saldo'] ?? 0.0,
            ];
        });

        $mostrador = $this->mostrador($negocio, $desde, $hasta);
        $dev = app(DevolucionesDelPeriodo::class)->de($negocio, $desde, $hasta);

        $porForma = [];
        foreach (['efectivo', 'qr', 'en_linea', 'fiado'] as $f) {
            $de = $pedidos->where('forma', $f);
            // Efectivo y fiado con domicilio, como los resta el corte; QR y en línea, lo de la tienda.
            $base = in_array($f, ['efectivo', 'fiado'], true) ? 'cobrado' : 'pagado';
            $porForma[$f] = ['total' => round((float) $de->sum($base), 2), 'pedidos' => $de->pluck('order_id')->values()->all()];
            if ($base === 'pagado') {
                // Lo que entró a Bold con domicilio: el tendero lo compara con lo que ve en su QR.
                $porForma[$f]['cobrado'] = round((float) $de->sum('cobrado'), 2);
                $porForma[$f]['domicilios'] = round($porForma[$f]['cobrado'] - $porForma[$f]['total'], 2);
            }
        }
        // Un medio más y no es efectivo en caja: la tienda ya tenía esa plata desde la devolución.
        $conSaldo = $pedidos->where('pagado_con_saldo', '>', 0);
        $porForma['saldo_a_favor'] = ['total' => round((float) $conSaldo->sum('pagado_con_saldo'), 2),
            'pedidos' => $conSaldo->pluck('order_id')->values()->all()];

        $valorPedidos = round((float) $pedidos->sum('valor'), 2);
        $vendido = round($valorPedidos + $mostrador['total'], 2);
        // Lo devuelto hoy resta el día en que se devolvió, aunque la venta fuera de otro día.
        $ventas = round($vendido - $dev['resta_a_tus_ventas'], 2);
        $comisionApp = round((float) $filas->sum('platform_fee'), 2);
        $comision = round($comisionApp + $mostrador['comision'] - $dev['comision_devuelta'], 2);
        $efectivoPedidos = $porForma['efectivo']['total'];
        $enEfectivo = round($efectivoPedidos + $mostrador['efectivo'] - $dev['por_donde']['caja'], 2);
        $teCorresponde = round($ventas - $comision - $dev['comision_bold'], 2);

        // El mismo cálculo del corte: lo que le toca por cada venta menos el efectivo que ya es suyo.
        $neto = (float) $filas->sum(fn ($v) => LiquidacionService::netoParaLaTienda($v)) + $mostrador['neto_qr'];
        $teLiquida = round($neto - $efectivoPedidos - $dev['resta_al_corte'], 2);
        // Lo pagado con saldo a favor ya lo tenía la tienda: VeciPa'Ya no se lo paga.
        $yaConSaldo = $porForma['saldo_a_favor']['total'];
        // corresponde − efectivo − fiado − transferencia − con_saldo + saldo_generado = te_liquida (test).
        $transferencia = round($mostrador['transferencia'] - $dev['transferencia_de_la_tienda'], 2);
        $fiado = round($porForma['fiado']['total'] - $dev['por_donde']['fiado'], 2);

        $efectivo = app(CustodiaDeEfectivo::class);
        $recibido = $this->recibidoDeDomiciliarios($negocio, $desde, $hasta);
        $enTienda = round((float) $filas->sum(fn ($v) => LiquidacionService::efectivoCobradoEnLaTienda($v)), 2);
        $estadoCaja = $this->caja->estado($negocio);
        $cifras = CifrasDeLaTienda::de($negocio, $desde, $hasta);
        // De las mismas cifras que Tu plata: el abono en efectivo se cuenta igual en todas las pantallas.
        $abonos = (float) $cifras['abonos_efectivo'];
        $base = (float) ($estadoCaja['base'] ?? 0);

        $conDomiciliarios = max(0.0, round($efectivoPedidos - $enTienda - $recibido, 2));

        $conDomicilioGratis = $filas->filter(fn ($v) => (float) $v->delivery_subsidy > 0);
        // El domicilio cobrado en efectivo o fiado es de VeciPa'Ya: está en la caja y el corte lo resta.
        $conDomicilio = $pedidos->whereIn('forma', ['efectivo', 'fiado'])
            ->map(fn (array $p) => round($p['cobrado'] - $p['pagado'], 2))->filter(fn (float $d) => $d > 0);
        // El domicilio pagado por QR o en línea también es de VeciPa'Ya: no suma en el QR de la tienda.
        $domiciliosPorQr = $pedidos->whereIn('forma', ['qr', 'en_linea'])
            ->map(fn (array $p) => round($p['cobrado'] - $p['pagado'], 2))->filter(fn (float $d) => $d > 0);

        $conteos = app(CuadreDeCaja::class)->conteos($negocio, $desde);
        $debesTener = round($base + $enTienda + $recibido + $mostrador['efectivo'] + $abonos - $dev['por_donde']['caja'], 2);
        $cancelados = $this->cancelados($negocio, $desde);

        return [
            'fecha' => $desde->toDateString(),
            'pedidos_entregados' => $pedidos->count(),
            'pedidos' => $pedidos->values()->all(),
            // Aparte y sin plata: un cancelado o rechazado no es venta del día.
            'pedidos_cancelados' => count($cancelados),
            'cancelados' => $cancelados,
            'mostrador' => $mostrador,
            'ventas' => $ventas,
            'ventas_antes_de_devoluciones' => $vendido,
            'devoluciones' => [
                'cuantas' => $dev['cuantas'],
                'total' => $dev['total'],
                'por_destino' => $dev['por_donde'],
                'resta_a_tus_ventas' => $dev['resta_a_tus_ventas'],
                // No salió plata: la tienda la guarda para la próxima compra del cliente.
                'saldo_generado' => $dev['saldo_generado'],
                'comision_devuelta' => $dev['comision_devuelta'],
                // La de Bold, solo cuando la causa fue de la tienda (dañado, equivocado o vencido).
                'comision_bold' => $dev['comision_bold'],
                'resta_al_corte' => $dev['resta_al_corte'],
                'perdida_por_danados' => $dev['perdida_por_danados'],
                'cambios_danados' => $dev['cambios_danados'],
                // De cualquier día: las transferencias del Mostrador que el tendero aún no marca hechas.
                'por_transferir_tienda' => app(DevolucionesDeLaTienda::class)->porTransferir($negocio),
            ],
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
                'devoluciones_en_efectivo' => $dev['por_donde']['caja'],
                // Abonos de fiado pagados en billetes: no son venta de hoy, pero están en la caja.
                'abonos_fiado_efectivo' => $abonos,
                'debes_tener' => $debesTener,
                'pendiente_domiciliarios' => round((float) $this->pendiente($efectivo, $negocio), 2),
            ],
            'fuera_de_caja' => round($porForma['qr']['total'] + $porForma['en_linea']['total'] + $mostrador['qr']
                + $mostrador['transferencia'] + $porForma['saldo_a_favor']['total'], 2),
            // Ya va dentro de «Con QR o datáfono»: aquí se separa el del Mostrador del de los domiciliarios.
            'con_datafono' => CobradoConDatafono::delDia($negocio, $desde, $hasta),
            'comision' => $comision,
            // El porcentaje congelado en los pedidos; sin pedidos, el del ajuste de hoy.
            'comision_porcentaje' => $valorPedidos > 0
                ? round($comisionApp / $valorPedidos * 100, 2)
                : round((float) Ajustes::valor('operacion.comision_plataforma') * 100, 2),
            'te_corresponde' => $teCorresponde,
            'ya_en_efectivo' => $enEfectivo,
            // De eso, lo que el domiciliario aún no entrega: la tienda no lo tiene en la mano todavía.
            'efectivo_con_domiciliarios' => $conDomiciliarios,
            'fiado' => $fiado,
            // Transferencias viejas del mostrador: esa plata ya es de la tienda.
            'transferencia' => $transferencia,
            'con_saldo' => $yaConSaldo,
            'te_liquida' => $teLiquida,
            'domicilios_cobrados' => [
                'pedidos' => $conDomicilio->count(),
                'total' => round((float) $conDomicilio->sum(), 2),
                'texto' => "Domicilios cobrados en efectivo: son de VeciPa'Ya y se descuentan de tu corte",
            ],
            'domicilios_por_qr' => [
                'pedidos' => $domiciliosPorQr->count(),
                'total' => round((float) $domiciliosPorQr->sum(), 2),
                'texto' => "Domicilios pagados con QR o en línea: son de VeciPa'Ya, por eso no suman en tu QR",
            ],
            // Si ya se contó, el último conteo; el panel esconde el efectivo mientras sea null.
            'cuadre' => $conteos[0] ?? null,
            'conteos' => $conteos,
            // Entró o salió plata después del último conteo: «Tu caja cuadró» ya no vale, hay que recontar.
            'conteo_vencido' => $conteos !== [] && app(CuadreDeCaja::class)->vencido($negocio, $conteos[0], $debesTener, $hasta),
            // El último cierre guardado del día y, solo hoy, si ya terminó el horario para cerrar.
            'cierre' => app(CierresDeLaTienda::class)->ultimoDelDia($negocio, $desde),
            'puede_cerrar' => $desde->isToday() ? app(CierresDeLaTienda::class)->puedeCerrar($negocio) : null,
            'domicilios_gratis' => [
                'pedidos' => $conDomicilioGratis->count(),
                'total' => round((float) $conDomicilioGratis->sum('delivery_subsidy'), 2),
                'texto' => "Domicilios gratis: los paga VeciPa'Ya, no tocan tu caja",
            ],
            // Las cifras del día con la definición de todas las pantallas: `ventas` es su `vendido`.
            'cifras' => $cifras,
        ];
    }

    /** @return list<array{order_id: int, total: float, rechazado: bool, motivo: string|null}> */
    private function cancelados(int $negocio, CarbonImmutable $desde): array
    {
        return VentasDelNegocio::canceladosDelDia($negocio, $desde, $desde->addDay())->toBase()
            ->orderBy('sales.id')
            ->get(['sales.id', 'sales.total', 'sales.accepted_at', 'sales.cancellation_reason'])
            ->map(fn ($v) => [
                'order_id' => (int) $v->id,
                'total' => round((float) $v->total, 2),
                // Sin aceptar: la tienda lo rechazó o el cliente se arrepintió antes.
                'rechazado' => $v->accepted_at === null,
                'motivo' => $v->cancellation_reason !== null ? (string) $v->cancellation_reason : null,
            ])->values()->all();
    }

    private static function forma(int $metodo): string
    {
        return match (true) {
            $metodo === 1 => 'efectivo',
            in_array($metodo, PagoEnLinea::DE_BOLD, true) => 'qr',
            $metodo === CreditoDeTienda::METODO => 'fiado',
            $metodo === SaldoAFavor::METODO => 'saldo_a_favor',
            default => 'en_linea',
        };
    }

    /** @return array{ventas: int, total: float, efectivo: float, qr: float, transferencia: float, fiado: float, comision: float, neto_qr: float} */
    private function mostrador(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $filas = VentasDelNegocio::delMostrador($negocio, $desde, $hasta)
            ->leftJoin('payments as p', 'p.id', '=', DB::raw(Payment::vigenteSql('sales.id')))
            ->get(['sales.id', 'sales.channel', 'sales.total', 'sales.platform_fee', 'p.payment_method_id as methods_id']);

        $efectivo = $filas->filter(fn ($v) => $v->methods_id === null || (int) $v->methods_id === 1);
        // Solo el QR del mostrador pasa por el corte: el efectivo y la transferencia ya son de la tienda.
        $qr = $filas->filter(fn ($v) => in_array((int) $v->methods_id, PagoEnLinea::DE_BOLD, true));
        $transferencia = $filas->filter(fn ($v) => (int) $v->methods_id === VentasDelNegocio::TRANSFERENCIA);
        // Lo fiado en el Mostrador no entra a la caja: el cliente lo debe en su libro.
        $fiado = $filas->filter(fn ($v) => (int) $v->methods_id === CreditoDeTienda::METODO);

        return [
            'ventas' => $filas->count(),
            'total' => round((float) $filas->sum('total'), 2),
            'efectivo' => round((float) $efectivo->sum('total'), 2),
            'qr' => round((float) $qr->sum('total'), 2),
            'transferencia' => round((float) $transferencia->sum('total'), 2),
            'fiado' => round((float) $fiado->sum('total'), 2),
            // Solo el 1,5 % de VeciPa'Ya: la comisión de Bold la paga la plataforma.
            'comision' => round((float) $qr->sum('platform_fee'), 2),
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
