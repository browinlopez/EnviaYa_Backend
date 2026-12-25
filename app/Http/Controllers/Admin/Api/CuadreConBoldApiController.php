<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CorrerCuadreRequest;
use App\Http\Requests\Admin\DescartarCobroSinPedidoRequest;
use App\Services\ConfirmacionDePago;
use App\Services\CuadreConBold;
use App\Services\PagoEnLinea;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// «Cuadre con Bold» del panel (ADR-009 hecho 42): un día por fila y sus diferencias.
class CuadreConBoldApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $dias = min(max((int) $request->query('days', 30), 1), 120);
        $cuadres = DB::table('reconciliations as c')
            ->leftJoin('reconciliation_items as i', 'i.reconciliation_id', '=', 'c.id')
            ->where('c.provider', CuadreConBold::PROVEEDOR)
            ->where('c.period_start', '>=', now()->subDays($dias)->toDateString())
            ->groupBy('c.id')->orderByDesc('c.period_start')
            ->select(['c.id', 'c.period_start as fecha', 'c.status', 'c.created_at', 'c.closed_at'])
            ->selectRaw("COUNT(i.id) FILTER (WHERE i.status = 'matched') AS cuadrados")
            ->selectRaw("COUNT(i.id) FILTER (WHERE i.status <> 'matched') AS diferencias")
            ->selectRaw("COUNT(i.id) FILTER (WHERE i.status <> 'matched' AND i.resolved_at IS NULL) AS pendientes")
            ->selectRaw('COALESCE(SUM(i.actual_amount) FILTER (WHERE i.payment_id IS NOT NULL), 0) AS cobrado_bold')
            ->selectRaw('COALESCE(SUM(i.expected_amount) FILTER (WHERE i.payment_id IS NOT NULL), 0) AS cobrado_nuestro')
            ->get();

        return response()->json(['data' => $cuadres, 'por_canal' => self::porCanal(
            fn ($q) => $q->join('reconciliations as c', 'c.id', '=', 'i.reconciliation_id')
                ->where('c.provider', CuadreConBold::PROVEEDOR)
                ->where('c.period_start', '>=', now()->subDays($dias)->toDateString()),
        )]);
    }

    // Lo cobrado según Bold y según nosotros, por canal: cada uno se cuadra contra su extracto.
    /** @return array<string, array{cobrado_bold: float, cobrado_nuestro: float, renglones: int, pendientes: int}> */
    private static function porCanal(\Closure $acotar): array
    {
        $canal = PagoEnLinea::canalSql('p.payment_method_id');
        $q = DB::table('reconciliation_items as i')->join('payments as p', 'p.id', '=', 'i.payment_id');
        $filas = $acotar($q)->groupByRaw($canal)
            ->selectRaw("{$canal} AS canal, COALESCE(SUM(i.actual_amount), 0) AS bold, COALESCE(SUM(i.expected_amount), 0) AS nuestro,"
                ." COUNT(*) AS renglones, COUNT(*) FILTER (WHERE i.status <> 'matched' AND i.resolved_at IS NULL) AS pendientes")
            ->get()->keyBy('canal');

        $porCanal = [];
        foreach (array_keys(PagoEnLinea::CANALES) as $nombre) {
            $f = $filas->get($nombre);
            $porCanal[$nombre] = ['cobrado_bold' => round((float) ($f->bold ?? 0), 2), 'cobrado_nuestro' => round((float) ($f->nuestro ?? 0), 2),
                'renglones' => (int) ($f->renglones ?? 0), 'pendientes' => (int) ($f->pendientes ?? 0)];
        }

        return $porCanal;
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $cuadre = DB::table('reconciliations')->where('id', $id)->where('provider', CuadreConBold::PROVEEDOR)->first();
        abort_if($cuadre === null, 404, 'Ese cuadre no existe.');

        $renglones = DB::table('reconciliation_items as i')
            ->leftJoin('payments as p', 'p.id', '=', 'i.payment_id')
            ->leftJoin('payment_refunds as d', 'd.id', '=', 'i.refund_id')
            ->leftJoin('payments as dp', 'dp.id', '=', 'd.payment_id')
            ->leftJoin('sales as s', 's.id', '=', DB::raw('COALESCE(p.sale_id, dp.sale_id)'))
            ->leftJoin('buyers as by', 'by.id', '=', 's.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            ->leftJoin('businesses as b', 'b.id', '=', 's.business_id')
            ->leftJoin('users as rp', 'rp.id', '=', 'i.resolved_by')
            ->where('i.reconciliation_id', $id)
            ->when(isset(PagoEnLinea::CANALES[(string) $request->query('canal')]), fn ($q) => $q->whereIn(
                DB::raw('COALESCE(p.payment_method_id, dp.payment_method_id)'), PagoEnLinea::CANALES[(string) $request->query('canal')],
            ))
            ->orderByRaw("(i.status = 'matched'), i.id")
            ->select(['i.id', 'i.external_reference', 'i.kind', 'i.status', 'i.expected_amount', 'i.actual_amount', 'i.notes',
                'i.payment_id', 'i.refund_id', 'p.payment_method_id as methods_id', 's.id as order_id', 'bu.name as buyer_name', 'b.name as business_name',
                'i.resolved_at', 'i.resolution_note', 'rp.name as resolved_by'])
            ->selectRaw(PagoEnLinea::canalSql('COALESCE(p.payment_method_id, dp.payment_method_id)').' AS canal')
            // Cobro sin pedido sin resolver: el panel ofrece Devolver, Asignar y Descartar sobre el pago.
            ->selectRaw('(EXISTS (SELECT 1 FROM payment_events e WHERE e.payment_intent_id = p.payment_intent_id'
                .' AND e.processing_error LIKE ?) AND NOT EXISTS (SELECT 1 FROM unmatched_capture_resolutions r'
                .' WHERE r.payment_intent_id = p.payment_intent_id)) AS cobro_sin_pedido', [ConfirmacionDePago::MARCA_SIN_CAPTURAR.'%'])
            ->get();

        return response()->json(['cuadre' => (array) $cuadre + CuadreConBold::resumen($id), 'data' => $renglones,
            'por_canal' => self::porCanal(fn ($q) => $q->where('i.reconciliation_id', $id))]);
    }

    public function resolver(DescartarCobroSinPedidoRequest $request, int $id): JsonResponse
    {
        abort_unless(DB::table('reconciliation_items')->where('id', $id)->exists(), 404, 'Esa diferencia no existe.');
        DB::transaction(fn () => CuadreConBold::resolverRenglon($id, (int) $request->user()->user_id, (string) $request->validated('nota')));

        return response()->json(['message' => 'Diferencia marcada como revisada.']);
    }

    public function correr(CorrerCuadreRequest $request, CuadreConBold $cuadre): JsonResponse
    {
        $dia = Carbon::parse((string) $request->validated('fecha'), 'America/Bogota');

        return response()->json(['message' => 'Cuadre listo.'] + $cuadre->cuadrar($dia, (int) $request->user()->user_id));
    }
}
