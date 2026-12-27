<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConsultarCobroEnBoldRequest;
use App\Http\Requests\Admin\DevolucionHechaRequest;
use App\Http\Requests\Admin\ReintentarDevolucionRequest;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentRefund;
use App\Queries\PedidosComoAntes;
use App\Services\CobrosVencidos;
use App\Services\ConfirmacionDePago;
use App\Services\DevolucionDelPedido;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use App\Services\PagoEnLinea;
use App\Services\Pagos\SaludDelAvisoDeBold;
use App\Support\ListadoPaginado;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PagosApiController extends Controller
{
    /** Valor de `provider` que la API daba al cobro contra entrega. */
    private const EFECTIVO = 'cash';

    private const METODO_EFECTIVO = 1;

    // El vocabulario de MySQL: `payments.status` decía approved/rejected y el efectivo era `cash`.
    private const ESTADO_SQL = "CASE p.status WHEN 'succeeded' THEN 'approved' WHEN 'failed' THEN 'rejected'"
        ." WHEN 'cancelled' THEN 'cancelled' ELSE 'pending' END";

    /** Pagos, paginados en el servidor: crecen al mismo ritmo que los pedidos. */
    public function payments(Request $request)
    {
        $deBold = self::deBold();
        // Pasarela, efectivo o ninguno: el fiado y la transferencia sin Bold no son plata de VeciPa'Ya.
        $proveedor = "(CASE WHEN {$deBold} THEN '".PagoEnLinea::PROVEEDOR."' WHEN p.payment_method_id = "
            .self::METODO_EFECTIVO." THEN '".self::EFECTIVO."' END)";
        $pagos = DB::table('payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            // El Mostrador es caja de la tienda; solo el cobrado con QR o datáfono pasa por VeciPa'Ya.
            ->where(fn ($w) => $w->whereRaw("s.channel IS DISTINCT FROM 'pos'")->orWhereRaw($deBold))
            // El borrador no es un pedido (ADR-006 hecho 3), salvo que Bold cobrara o aún deba contestar.
            ->where(fn ($w) => $w->where('s.status', '!=', 'draft')->orWhereExists(self::marca())
                ->orWhere(fn ($e) => $e->where('p.status', 'pending')->whereNotNull('p.payment_intent_id')))
            ->leftJoin('unmatched_capture_resolutions as ucr', 'ucr.payment_intent_id', '=', 'p.payment_intent_id')
            ->leftJoin('payment_refunds as pr', fn ($j) => $j->on('pr.payment_id', '=', 'p.id')
                ->whereRaw('pr.id = (SELECT MAX(r2.id) FROM payment_refunds r2 WHERE r2.payment_id = p.id)'))
            ->select([
                'p.id as payments_id', 'p.sale_id as orderSales_id', 'p.provider_payment_id', 'p.amount', 'p.gateway_fee',
                's.subtotal', 's.total', 's.delivery_fee as domicilio', 's.courier_fee as domiciliary_fee',
                's.discount as descuento', 's.tax_total as impuestos', 'p.created_at', 'p.payment_method_id', 's.business_id', 's.buyer_id',
                's.platform_fee as comision_plataforma',
                // Lo que pone la tienda del descuento: el resto lo asume VeciPa'Ya y no le baja el neto.
                DB::raw(DescuentoDeLaVenta::pagadoPorSql('business', 's.id').' as descuento_negocio'),
                'pr.id as refund_id', 'pr.status as refund_v3', 'pr.provider_refund_id',
                // El buscador compara texto: el número del pedido se busca como texto.
                DB::raw('p.sale_id::text as pedido_texto'),
                'ucr.note as captura_nota', 'ucr.resolved_at as captura_resuelta_at', 'ucr.resolved_by as captura_resuelto_por_id',
            ])
            ->selectRaw("(CASE ucr.action WHEN 'refund' THEN 'devuelto' WHEN 'assign' THEN 'asignado'"
                ." WHEN 'dismiss' THEN 'descartado' END) as captura_resolucion")
            // Lo resuelto en «Cobros sin pedido» deja de estar pendiente; la marca sigue en el evento.
            ->selectSub(self::marca()->whereNotExists(fn ($r) => $r->from('unmatched_capture_resolutions as r')
                ->whereColumn('r.payment_intent_id', 'p.payment_intent_id')), 'sin_capturar')
            ->selectRaw("{$proveedor} as provider")
            ->selectRaw("(CASE WHEN p.status = 'succeeded' THEN 1 ELSE 0 END) as payment_status")
            ->selectRaw('('.self::ESTADO_SQL.') as status')
            ->selectRaw('COALESCE(p.paid_at, p.created_at) as payment_date')
            // El datáfono no se consulta en la API de pagos en línea: Bold no lo conoce ahí.
            ->selectRaw("(p.payment_intent_id IS NOT NULL AND p.status IN ('pending', 'cancelled') AND p.payment_method_id <> "
                .PagoEnLinea::DATAFONO.') as consultable');

        $q = DB::query()->fromSub($pagos, 'p')
            ->leftJoin('buyers as by', 'by.id', '=', 'p.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            // El negocio del pedido: para conciliar y pagarle a cada uno hace falta saber de qué tienda es.
            ->leftJoin('businesses as b', 'b.id', '=', 'p.business_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'p.payment_method_id')
            ->leftJoin('users as rp', 'rp.id', '=', 'p.captura_resuelto_por_id')
            ->leftJoinSub(PedidosComoAntes::consulta(), 'o', 'o.orderSales_id', '=', 'p.orderSales_id')
            ->select([
                'p.payments_id', 'p.orderSales_id', 'p.provider', 'p.provider_payment_id',
                'p.amount', 'p.subtotal', 'p.total', 'p.domicilio', 'p.domiciliary_fee', 'p.descuento', 'p.impuestos',
                'p.comision_plataforma', 'p.descuento_negocio',
                'p.payment_status', 'p.status', 'p.payment_date', 'p.created_at',
                'bu.name as buyer_name', 'pm.name as method_name',
                'b.id as busines_id', 'b.name as business_name', 'b.logo as business_logo',
                // Un pago aprobado de un pedido en camino no es lo mismo que uno entregado.
                'o.state as order_state', 'o.delivery_date',
                // La última devolución, para reintentarla o darla por hecha desde el panel.
                'p.refund_id', 'p.payment_method_id as methods_id',
                // Quién, cuándo y cómo se resolvió el cobro sin pedido: la auditoría que ve el panel.
                'p.captura_resolucion', 'p.captura_nota', 'p.captura_resuelta_at', 'rp.name as captura_resuelta_por',
                // La comisión de Bold congelada al cobrar; siempre estimada, porque Bold no la informa.
                'p.gateway_fee',
            ])
            // El Mostrador y el borrador no tienen ficha en Órdenes: «Ver el pedido» no lleva a ninguna.
            ->selectRaw('(o."orderSales_id" IS NOT NULL) as es_pedido')
            ->selectRaw("(p.provider = 'bold' AND p.payment_status = 1) as gateway_fee_estimada")
            // «A quién le toca», como el reporte financiero: a VeciPa'Ya le queda tras Bold y el domiciliario.
            ->selectRaw('ROUND(COALESCE(p.subtotal, 0) - COALESCE(p.descuento_negocio, 0) - COALESCE(p.comision_plataforma, 0), 2)'
                .' as reparto_negocio')
            ->selectRaw('ROUND(COALESCE(p.total, p.amount) - (COALESCE(p.subtotal, 0) - COALESCE(p.descuento_negocio, 0)'
                .' - COALESCE(p.comision_plataforma, 0)) - COALESCE(p.domiciliary_fee, 0) - COALESCE(p.gateway_fee, 0), 2) as reparto_vecipaya')
            // Cobrado por Bold sin casar con el pedido (tarde, cancelado u otro monto): devolver a mano.
            ->selectRaw('(p.sin_capturar IS NOT NULL) as cobro_sin_capturar')
            ->addSelect('p.sin_capturar as cobro_sin_capturar_motivo')
            // Con cobro en Bold sin cerrar: el panel ofrece «Consultar a Bold».
            ->selectRaw("(p.provider = 'bold' AND p.consultable) as consultable_en_bold")
            ->selectRaw('(CASE WHEN p.refund_id IS NULL THEN NULL ELSE '.self::devolucionComoAntes().' END) as refund_status');

        $this->filtrarPagos($q, $request);

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['bu.name', 'b.name', 'p.provider_payment_id', 'p.pedido_texto'],
            ordenables: [
                'payments_id' => 'p.payments_id',
                'amount' => 'p.amount',
                'total' => 'p.total',
                'payment_date' => 'p.payment_date',
                'business_name' => 'b.name',
            ],
            ordenPorDefecto: 'payments_id',
            resumen: fn ($filtrada) => $this->resumenDePagos($filtrada),
        ));
    }

    // La marca que deja `ConfirmacionDePago::marcarSinCapturar` o el aviso de Bold, por intento.
    private static function marca(): Builder
    {
        return DB::table('payment_events as e')->select('e.processing_error')
            ->whereColumn('e.payment_intent_id', 'p.payment_intent_id')
            ->where('e.processing_error', 'like', ConfirmacionDePago::MARCA_SIN_CAPTURAR.'%')
            ->orderByDesc('e.id')->limit(1);
    }

    // Como el corte: Bold cobró por la pasarela o con el QR y el datáfono, en la puerta o el mostrador.
    private static function deBold(): string
    {
        return "(p.provider = '".PagoEnLinea::PROVEEDOR."' OR p.payment_method_id IN (".implode(', ', PagoEnLinea::DE_BOLD).'))';
    }

    // `PaymentRefund::comoAntes` en SQL, sobre la fila derivada `p`.
    private static function devolucionComoAntes(): string
    {
        $anulacion = PaymentRefund::PREFIJO_ANULACION;
        $tienda = RegistroDeLaDevolucion::POR_LA_TIENDA;

        return "CASE WHEN p.refund_v3 = 'succeeded' AND p.provider_refund_id LIKE '{$anulacion}%' THEN 'anulada'"
            ." WHEN p.refund_v3 = 'succeeded' THEN 'devuelta' WHEN p.refund_v3 IN ('failed', 'cancelled') THEN 'rechazada'"
            ." WHEN p.provider_refund_id LIKE '{$tienda}%' THEN 'de_la_tienda'"
            ." WHEN p.provider_refund_id IS NOT NULL AND p.provider_refund_id <> '' THEN 'solicitada'"
            .' WHEN p.payment_method_id = '.Payment::METODO_TARJETA." THEN 'pendiente' ELSE 'manual' END";
    }

    private function filtrarPagos($q, Request $request): void
    {
        if ($negocio = (int) $request->query('business_id')) {
            $q->where('p.business_id', $negocio);
        }

        $desde = $request->query('desde');
        $hasta = $request->query('hasta');
        if ($desde && $hasta) {
            $q->whereBetween('p.payment_date', [
                Carbon::parse($desde)->startOfDay(),
                Carbon::parse($hasta)->endOfDay(),
            ]);
        } elseif ($dias = (int) $request->query('days')) {
            $q->where('p.payment_date', '>=', Carbon::now()->subDays($dias));
        }

        // Efectivo contra pasarela. El corte es por `provider` y no por el
        // método declarado en el pedido: lo que importa para cuadrar la caja es
        // por dónde entró la plata, no por dónde se dijo que iba a entrar.
        $canal = (string) $request->query('channel');
        match (true) {
            $canal === 'cash' => $q->where('p.provider', self::EFECTIVO),
            $canal === 'gateway' => $q->where('p.provider', PagoEnLinea::PROVEEDOR),
            // QR, datáfono, enlace o Nequi: cada canal de Bold se cuadra aparte contra su extracto.
            isset(PagoEnLinea::CANALES[$canal]) => $q->where('p.provider', PagoEnLinea::PROVEEDOR)
                ->whereIn('p.payment_method_id', PagoEnLinea::CANALES[$canal]),
            default => null,
        };

        match ($request->query('status_group')) {
            'aprobados' => $q->where('p.status', 'approved'),
            'pendientes' => $q->where('p.status', 'pending'),
            'fallidos' => $q->whereIn('p.status', ['rejected', 'cancelled']),
            'sin_capturar' => $q->whereNotNull('p.sin_capturar'),
            'sin_capturar_resueltos' => $q->whereNotNull('p.captura_resolucion'),
            default => null,
        };
    }

    // Indicadores sobre todo lo filtrado; `total` es el del pedido y `amount` lo cobrado.
    private function resumenDePagos($q): array
    {
        $ok = "'approved'";
        $efectivo = self::EFECTIVO;
        $bold = PagoEnLinea::PROVEEDOR;
        // El fiado no es plata recibida: Recaudado es solo lo que entró en efectivo o por Bold.
        $recibido = "p.status IN ({$ok}) AND p.provider IN ('{$efectivo}', '{$bold}')";

        $r = ListadoPaginado::soloAgregados($q, "
            COUNT(*) as n,
            COALESCE(SUM(p.amount), 0) as monto,
            COALESCE(SUM(CASE WHEN {$recibido} THEN p.amount ELSE 0 END), 0) as recaudado,
            SUM(CASE WHEN p.status IN ({$ok}) THEN 1 ELSE 0 END) as aprobados_n,
            COALESCE(SUM(CASE WHEN p.status = 'pending' THEN p.amount ELSE 0 END), 0) as pendiente,
            SUM(CASE WHEN p.status = 'pending' THEN 1 ELSE 0 END) as pendiente_n,
            COALESCE(SUM(CASE WHEN p.status IN ({$ok}) AND p.provider = '{$efectivo}' THEN p.amount ELSE 0 END), 0) as efectivo,
            SUM(CASE WHEN p.status IN ({$ok}) AND p.provider = '{$efectivo}' THEN 1 ELSE 0 END) as efectivo_n,
            COALESCE(SUM(CASE WHEN p.status IN ({$ok}) AND p.provider = '{$bold}' THEN p.amount ELSE 0 END), 0) as pasarela,
            SUM(CASE WHEN p.status IN ({$ok}) AND p.provider = '{$bold}' THEN 1 ELSE 0 END) as pasarela_n,
            COALESCE(SUM(CASE WHEN p.status IN ({$ok}) THEN p.domiciliary_fee ELSE 0 END), 0) as comisiones,
            COALESCE(SUM(CASE WHEN p.status IN ({$ok}) THEN p.gateway_fee ELSE 0 END), 0) as comision_bold
        ");

        return [
            // Todo lo filtrado, cobrado o no: «Cobros sin pedido» lo usa como el monto en juego.
            'n' => (int) ($r->n ?? 0),
            'monto' => round((float) ($r->monto ?? 0), 2),
            'recaudado' => round((float) ($r->recaudado ?? 0), 2),
            'aprobadosN' => (int) ($r->aprobados_n ?? 0),
            'pendiente' => round((float) ($r->pendiente ?? 0), 2),
            'pendienteN' => (int) ($r->pendiente_n ?? 0),
            'efectivo' => round((float) ($r->efectivo ?? 0), 2),
            'efectivoN' => (int) ($r->efectivo_n ?? 0),
            'pasarela' => round((float) ($r->pasarela ?? 0), 2),
            'pasarelaN' => (int) ($r->pasarela_n ?? 0),
            'comisiones' => round((float) ($r->comisiones ?? 0), 2),
            // Lo que se quedó Bold de lo filtrado, con la tarifa del panel (Bold no la informa).
            'comisionBold' => round((float) ($r->comision_bold ?? 0), 2),
            'comisionBoldEstimada' => true,
            'porCanal' => $this->boldPorCanal($q),
        ];
    }

    // Lo aprobado por Bold en cada canal, sobre lo filtrado: suma lo mismo que «Por pasarela».
    /** @return array<string, array{monto: float, n: int, comisionBold: float}> */
    private function boldPorCanal($q): array
    {
        $canal = PagoEnLinea::canalSql('p.payment_method_id');
        $base = clone $q;
        $base->columns = null;
        $base->bindings['select'] = [];
        $filas = $base->reorder()->where('p.status', 'approved')->where('p.provider', PagoEnLinea::PROVEEDOR)
            ->groupByRaw($canal)
            ->selectRaw("{$canal} as canal, COALESCE(SUM(p.amount), 0) as monto, COUNT(*) as n,"
                .' COALESCE(SUM(p.gateway_fee), 0) as comision')
            ->get()->keyBy('canal');

        $porCanal = [];
        foreach ([...array_keys(PagoEnLinea::CANALES), 'otro'] as $nombre) {
            $f = $filas->get($nombre === 'otro' ? '' : $nombre);
            $porCanal[$nombre] = ['monto' => round((float) ($f->monto ?? 0), 2), 'n' => (int) ($f->n ?? 0),
                'comisionBold' => round((float) ($f->comision ?? 0), 2)];
        }

        return $porCanal;
    }

    // Si Bold está avisando sus cobros: el panel lo muestra arriba de Pagos cuando no.
    public function avisoDeBold(SaludDelAvisoDeBold $salud): JsonResponse
    {
        return response()->json(['data' => $salud->estado() + ['webhook' => url('/v1/webhooks/bold')]]);
    }

    // Le pregunta a Bold por un cobro sin cerrar; si cobró, el pedido sigue su flujo como con el aviso.
    public function consultarEnBold(ConsultarCobroEnBoldRequest $request, int $id, CobrosVencidos $cobros)
    {
        $pago = Payment::findOr($id, fn () => abort(404, 'El pago no existe.'));
        $intento = $pago->payment_intent_id ? PaymentIntent::find($pago->payment_intent_id) : null;

        if ($intento === null || $intento->provider !== 'bold') {
            return response()->json(['message' => 'Ese pago no pasó por Bold.'], 409);
        }

        ['resultado' => $resultado, 'bold' => $bold] = $cobros->consultarAhora($intento);

        $mensaje = match ($resultado) {
            ConfirmacionDePago::COBRADO => 'Bold confirmó el pago: el pedido ya le aparece a la tienda.',
            ConfirmacionDePago::RECHAZADO => 'Bold dice que este cobro no se logró.',
            ConfirmacionDePago::EN_CURSO => 'Bold aún lo tiene en curso. Vuelve a consultar en unos minutos.',
            CobrosVencidos::SIN_RESPUESTA => 'Bold no contestó. Intenta de nuevo en un momento.',
            default => 'Bold contestó, pero el cobro quedó para revisar en «Cobros sin pedido».',
        };

        return response()->json(['message' => $mensaje, 'resultado' => $resultado, 'bold' => $bold], $resultado === CobrosVencidos::SIN_RESPUESTA ? 502 : 200);
    }

    // Una devolución de tarjeta que Bold no tomó (`pendiente`) o rechazó, otra vez a la pasarela.
    public function reintentarDevolucion(ReintentarDevolucionRequest $request, int $id, DevolucionDelPedido $devoluciones)
    {
        $devolucion = PaymentRefund::findOr($id, fn () => abort(404, 'La devolución no existe.'));

        try {
            $hecha = $devoluciones->reintentar($devolucion, $request->user()?->user_id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Devolución enviada otra vez a Bold.', 'refund' => $this->devolucion($hecha)]);
    }

    public function marcarDevolucionHecha(DevolucionHechaRequest $request, int $id, DevolucionDelPedido $devoluciones)
    {
        $devolucion = PaymentRefund::findOr($id, fn () => abort(404, 'La devolución no existe.'));

        try {
            $hecha = $devoluciones->marcarHecha($devolucion, (string) $request->validated('reference'));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Devolución marcada como hecha.', 'refund' => $this->devolucion($hecha)]);
    }

    /** @return array<string, mixed> */
    private function devolucion(PaymentRefund $d): array
    {
        $pago = $d->payment;

        return [
            'refund_id' => $d->id,
            'payments_id' => $d->payment_id,
            'orderSales_id' => (int) $pago->sale_id,
            'amount' => $d->amount,
            'refund_status' => $d->comoAntes((int) $pago->payment_method_id),
            'reference' => $d->provider_refund_id,
            'confirmed_at' => $d->confirmed_at,
        ];
    }
}
