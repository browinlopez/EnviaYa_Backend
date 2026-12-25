<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ActualizarLiquidacionRequest;
use App\Http\Requests\Admin\FiltrarLiquidacionesRequest;
use App\Http\Requests\Admin\GenerarLiquidacionRequest;
use App\Http\Requests\Admin\RegistrarAjusteRequest;
use App\Http\Requests\Admin\RegistrarGiroRequest;
use App\Models\Operacion\Settlement;
use App\Queries\VentasSinCorte;
use App\Services\LiquidacionService;
use App\Support\ErrorParaElCliente;
use App\Support\FiltroDeFechas;
use App\Support\RangoDeFechas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// ADR-009 §2: aprobar el corte y girarle son dos pasos; el panel ve lo pagado y lo pendiente.
class OperacionApiController extends Controller
{
    private const PAGADO_SQL = "(SELECT COALESCE(SUM(p.amount), 0) FROM payouts p WHERE p.settlement_id = settlements.id AND p.status = 'paid')";

    public function __construct(private readonly LiquidacionService $liquidaciones) {}

    public function liquidaciones(FiltrarLiquidacionesRequest $request): JsonResponse
    {
        $q = Settlement::conCuentas()
            ->leftJoin('businesses as b', 'b.id', '=', 'settlements.business_id')
            ->leftJoin('couriers as d', 'd.id', '=', 'settlements.courier_id')
            ->leftJoin('users as du', 'du.id', '=', 'd.user_id')
            ->addSelect(['b.name as business_name', 'du.name as domiciliary_name'])
            ->orderByDesc('settlements.id');

        if ($request->filled('type')) {
            $q->where('settlements.type', Settlement::TIPOS[(string) $request->query('type')] ?? (string) $request->query('type'));
        }

        if ($request->filled('state')) {
            $this->enEstado($q, (int) $request->query('state'));
        }

        if ($request->filled('business_id')) {
            $q->where('settlements.business_id', (int) $request->query('business_id'));
        }

        // Un corte es un periodo: entra si sus días se cruzan con los elegidos, en lista y cifras.
        $rango = RangoDeFechas::delPanel($request);
        RangoDeFechas::cruzar($q, $rango, 'settlements.period_start', 'settlements.period_end');
        $cortes = fn () => RangoDeFechas::cruzar(
            DB::table('settlements'), $rango, 'settlements.period_start', 'settlements.period_end',
        );
        $pagos = DB::table('payouts')->where('status', 'paid');

        return response()->json([
            'data' => $q->get(),
            'summary' => [
                // Un borrador todavía no es deuda: se reporta aparte para no inflar lo que hay que girar.
                'por_pagar' => round((float) $cortes()->where('status', 'approved')
                    ->selectRaw('COALESCE(SUM(settlements.net_payable - '.self::PAGADO_SQL.'), 0) as s')->value('s'), 2),
                'en_borrador' => round((float) $cortes()->where('status', 'draft')->sum('net_payable'), 2),
                // Con fechas elegidas, lo girado en ellas; sin fechas, lo del mes en curso.
                'pagado_mes' => round((float) ($rango
                    ? RangoDeFechas::recortar($pagos, $rango, 'paid_at')
                    : FiltroDeFechas::elMes($pagos, 'paid_at', (int) now()->year, (int) now()->month)
                )->sum('amount'), 2),
                'borradores' => $cortes()->where('status', 'draft')->count(),

            ],
        ]);
    }

    // Qué tiendas vendieron cada día y qué días quedaron sin corte, para generarlos de una vez.
    public function ventasSinCorte(Request $request): JsonResponse
    {
        $hasta = $request->validate(['hasta' => ['nullable', 'date_format:Y-m-d']])['hasta'] ?? null;

        return response()->json(VentasSinCorte::resumen($hasta));
    }

    public function showLiquidacion($id): JsonResponse
    {
        $corte = $this->corte($id)->load(['items', 'payouts', 'adjustments.autor', 'adjustments.anulador'])->toArray();
        $corte['items'] = $this->pedidosDelCorte($corte['items'] ?? []);

        return response()->json($corte);
    }

    // Cada renglón con fecha, canal, entrega, medio y comisión: el corte se lee sin abrir pedidos.
    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function pedidosDelCorte(array $items): array
    {
        $ventas = DB::table('sales as s')
            ->whereIn('s.id', array_map(fn ($i) => (int) $i['order_id'], $items))
            ->select('s.id', 's.channel', 's.fulfillment_type', 's.platform_fee')
            ->selectRaw('coalesce(s.completed_at, s.created_at) as fecha')
            ->selectSub(fn ($q) => $q->from('payments as p')->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
                ->whereColumn('p.sale_id', 's.id')->where('p.status', 'succeeded')
                ->orderByDesc('p.id')->limit(1)->select('m.name'), 'medio')
            ->get()->keyBy('id');

        return array_map(function (array $i) use ($ventas) {
            $v = $ventas->get((int) $i['order_id']);

            return [...$i,
                'fecha' => $v?->fecha ? Carbon::parse($v->fecha)->toIso8601String() : null,
                'canal' => $v?->channel,
                'entrega' => $v?->fulfillment_type,
                'medio' => $v?->medio,
                'comision' => $v ? round((float) $v->platform_fee, 2) : null,
            ];
        }, $items);
    }

    public function generarLiquidacion(GenerarLiquidacionRequest $request): JsonResponse
    {
        $datos = $request->validated();

        try {
            $liq = $this->liquidaciones->generar(
                $datos['type'], (int) $datos['target_id'], $datos['period_start'], $datos['period_end'], $request->user()?->getKey(),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        // La lectura de arriba dice qué tiendas quedan sin corte: con el corte nuevo ya cambió.
        Cache::forget('lectura-modulo:liquidaciones');

        return response()->json([
            'message' => 'Liquidación generada con '.$liq->toArray()['orders_count'].' pedido(s).',
            'id' => $liq->id,
        ], 201);
    }

    // Compatible con el panel de hoy: `state` 2 con referencia registra un giro por todo lo pendiente.
    public function updateLiquidacion(ActualizarLiquidacionRequest $request, $id): JsonResponse
    {
        $s = $this->corte($id);
        $datos = $request->validated();
        $actual = $s->estadoDeAntes();
        $nuevo = array_key_exists('state', $datos) ? (int) $datos['state'] : $actual;

        // Aprobar o pagar cambia los borradores que cuenta la lectura de arriba.
        Cache::forget('lectura-modulo:liquidaciones');

        try {
            match (true) {
                $nuevo === $actual => $this->anotar($s, $datos),
                $nuevo === Settlement::APROBADA && $actual === Settlement::BORRADOR => $this->aprobar($s, $datos),
                $nuevo === Settlement::ANULADA && $actual === Settlement::BORRADOR => $this->liquidaciones->anular($s),
                $nuevo === Settlement::PAGADA && $actual === Settlement::APROBADA => $this->pagarTodo($s, $datos),
                $nuevo === Settlement::ANULADA => throw new RuntimeException(
                    'Una liquidación aprobada ya no se anula: corrige la diferencia en el siguiente corte.'),
                default => throw new RuntimeException(
                    'Una liquidación aprobada no vuelve a borrador. Anúlala y genera una nueva.'),
            };
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json(['message' => 'Liquidación actualizada.']);
    }

    // La V3 no borra cortes: el borrador se anula y suelta sus ventas para el próximo.
    public function deleteLiquidacion($id): JsonResponse
    {
        $s = $this->corte($id);

        if (! $s->editable()) {
            return response()->json([
                'message' => 'Solo se puede eliminar una liquidación en borrador. Si ya se aprobó, anúlala.',
            ], 422);
        }

        try {
            $this->liquidaciones->anular($s);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        Cache::forget('lectura-modulo:liquidaciones');

        return response()->json(['message' => 'Liquidación eliminada.']);
    }

    public function registrarGiro(RegistrarGiroRequest $request, $id): JsonResponse
    {
        $s = $this->corte($id);
        $datos = $request->validated();

        try {
            $giro = $this->liquidaciones->girar(
                $s, (float) $datos['amount'], $datos['channel'] ?? 'transferencia', $datos['reference'],
                $request->header('Idempotency-Key'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        $fresco = $this->corte($id);

        return response()->json([
            'message' => 'Giro registrado.',
            'payout' => $giro->fresh(),
            'paid' => number_format($fresco->pagado(), 2, '.', ''),
            'outstanding' => number_format($fresco->pendiente(), 2, '.', ''),
            'state' => $fresco->estadoDeAntes(),
        ], 201);
    }

    public function registrarAjuste(RegistrarAjusteRequest $request, $id): JsonResponse
    {
        $s = $this->corte($id);
        $datos = $request->validated();

        try {
            $ajuste = $this->liquidaciones->agregarAjuste($s, (float) $datos['amount'], $datos['reason'], (int) $request->user()->getKey());
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json($this->conAjustes($id, 'Ajuste agregado.', $ajuste->id), 201);
    }

    public function anularAjuste($id, $ajuste): JsonResponse
    {
        $s = $this->corte($id);

        try {
            $this->liquidaciones->anularAjuste($s, (int) $ajuste, (int) request()->user()->getKey());
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json($this->conAjustes($id, 'Ajuste anulado.', (int) $ajuste));
    }

    /** @return array<string, mixed> */
    private function conAjustes(mixed $id, string $mensaje, int $ajusteId): array
    {
        $fresco = $this->corte($id)->toArray();

        return [
            'message' => $mensaje,
            'adjustment_id' => $ajusteId,
            'adjustments_total' => $fresco['adjustments_total'],
            'net_payable' => $fresco['net_payable'],
            'outstanding' => $fresco['outstanding'],
        ];
    }

    private function corte(mixed $id): Settlement
    {
        return Settlement::conCuentas()->findOr((int) $id, fn () => abort(404, 'La liquidación no existe.'));
    }

    /** @param array<string, mixed> $datos */
    private function anotar(Settlement $s, array $datos): void
    {
        if (! array_key_exists('notes', $datos) || $datos['notes'] === $s->notes) {
            return;
        }

        if (! $s->editable()) {
            throw new RuntimeException('Una liquidación aprobada ya no se edita.');
        }

        $s->forceFill(['notes' => $datos['notes']])->save();
    }

    /** @param array<string, mixed> $datos */
    private function aprobar(Settlement $s, array $datos): void
    {
        $this->anotar($s, $datos);
        $this->liquidaciones->aprobar($s);
    }

    /** @param array<string, mixed> $datos */
    private function pagarTodo(Settlement $s, array $datos): void
    {
        $referencia = trim((string) ($datos['payment_reference'] ?? ''));

        if ($referencia === '') {
            throw new RuntimeException('Para marcarla como pagada hace falta la referencia de la transferencia.');
        }

        $this->liquidaciones->girar($s, $s->pendiente(), 'transferencia', $referencia, request()->header('Idempotency-Key'));
    }

    /** @param Builder<Settlement> $q */
    private function enEstado(Builder $q, int $estado): void
    {
        $pagada = 'settlements.net_payable > 0 AND '.self::PAGADO_SQL.' >= settlements.net_payable';

        match ($estado) {
            Settlement::BORRADOR => $q->where('settlements.status', 'draft'),
            Settlement::ANULADA => $q->where('settlements.status', 'cancelled'),
            Settlement::PAGADA => $q->where('settlements.status', 'approved')->whereRaw($pagada),
            default => $q->where('settlements.status', 'approved')->whereRaw("NOT ({$pagada})"),
        };
    }
}
