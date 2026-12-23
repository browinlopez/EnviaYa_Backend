<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\ActualizarGastoRequest;
use App\Http\Requests\Negocio\CrearGastoRequest;
use App\Http\Requests\Negocio\CuentaDelNegocioRequest;
use App\Http\Requests\Negocio\GuardarCostosRequest;
use App\Models\Negocio\GastoDelMes;
use App\Models\Negocio\GastoDelNegocio;
use App\Models\Order\OrdersSales;
use App\Models\Product\ProductBusiness;
use App\Services\CuentaDelNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «CUÁNTO TE QUEDA»: la cuenta del negocio, los costos de sus productos y
 * sus gastos. Ver `App\Services\CuentaDelNegocio`.
 *
 * Todo va dentro del grupo `negocio`: el negocio sale de la sesión
 * (`busines_id` del middleware), nunca de lo que mande la app.
 */
class CuantoTeQuedaController extends Controller
{
    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }

    /**
     * GET negocio/cuanto-te-queda?periodo=mes|semana&fecha=YYYY-MM-DD
     *  o  negocio/cuanto-te-queda?desde=YYYY-MM-DD&hasta=YYYY-MM-DD
     */
    public function cuenta(CuentaDelNegocioRequest $request, CuentaDelNegocio $cuenta): JsonResponse
    {
        $datos = $request->validated();

        if (isset($datos['desde'], $datos['hasta'])) {
            return response()->json($cuenta->entre(
                $this->negocio($request),
                Carbon::parse($datos['desde']),
                Carbon::parse($datos['hasta']),
            ));
        }

        return response()->json($cuenta->para(
            $this->negocio($request),
            $datos['periodo'] ?? 'mes',
            isset($datos['fecha']) ? Carbon::parse($datos['fecha']) : now(),
        ));
    }

    /**
     * GET negocio/costos — los productos de la tienda con su precio y su
     * costo, los que más se venden primero: son los que más mueven la cuenta.
     */
    public function costos(Request $request): JsonResponse
    {
        $negocio = $this->negocio($request);

        // Como antes, solo los pedidos entregados (app y chat); el mostrador no ordena esta lista.
        $vendidos = DB::table('sale_items as d')
            ->join('sales as o', 'o.id', '=', 'd.sale_id')
            ->where('o.business_id', $negocio)
            ->whereIn('o.channel', OrdersSales::CANALES_DE_PEDIDO)
            ->where('o.status', 'completed')
            ->where('o.completed_at', '>=', now()->subDays(60))
            ->groupBy('d.product_id')
            ->pluck(DB::raw('COUNT(*) as veces'), 'd.product_id');

        $productos = ProductBusiness::withoutEagerLoads()->with('product:id,name,image')
            ->where('business_id', $negocio)
            ->where('is_active', true)
            ->get()
            ->map(fn (ProductBusiness $r) => [
                'products_id' => (int) $r->product_id,
                'nombre' => (string) $r->product?->name,
                'imagen' => $r->product?->image,
                'precio' => (float) $r->price,
                'costo' => $r->costo,
                'unidad' => $r->sale_unit,
                'vendidos' => (int) ($vendidos[$r->product_id] ?? 0),
            ])
            ->sortBy([['vendidos', 'desc'], ['nombre', 'asc']])
            ->values();

        return response()->json([
            'productos' => $productos,
            'sin_costo' => $productos->whereNull('costo')->count(),
        ]);
    }

    /** PUT negocio/costos — { costos: [{ products_id, costo }] }. `costo` null lo borra. */
    public function guardarCostos(GuardarCostosRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $negocio = $this->negocio($request);
        $cambiados = 0;

        foreach ($datos['costos'] as $c) {
            $oferta = ProductBusiness::where('business_id', $negocio)
                ->where('product_id', $c['products_id'])
                ->where('is_active', true)
                ->first();

            // El costo va por la unidad en que se guarda: el de la libra se pasa a gramos.
            if ($oferta) {
                $costo = $c['costo'] ?? null;
                $unitario = $costo === null ? null : round((float) $costo / $oferta->factorDeLaUnidad(), 4);
                $oferta->fill(['unit_cost' => $unitario] + $oferta->promedioDesdeElCostoManual($unitario))->save();
                $cambiados++;
            }
        }

        return response()->json(['message' => 'Costos guardados.', 'cambiados' => $cambiados]);
    }

    /** GET negocio/gastos — los vigentes, con lo que valen este mes. */
    public function gastos(Request $request): JsonResponse
    {
        $periodo = now()->format('Y-m');
        $gastos = GastoDelNegocio::where('business_id', $this->negocio($request))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->startOfMonth()->toDateString()))
            ->with('meses')
            ->get()
            // Como antes: por la palabra en español (`mensual` antes que `una_vez`) y el más caro primero.
            ->sortBy([['frecuencia', 'asc'], fn (GastoDelNegocio $a, GastoDelNegocio $b) => (float) $b->amount <=> (float) $a->amount])
            ->values()
            ->map(fn (GastoDelNegocio $g) => $this->comoSeVe($g, $periodo));

        return response()->json([
            'gastos' => $gastos,
            'tipos' => GastoDelNegocio::TIPOS,
        ]);
    }

    /** POST negocio/gastos */
    public function crearGasto(CrearGastoRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $gasto = GastoDelNegocio::create([
            'business_id' => $this->negocio($request),
            'type' => GastoDelNegocio::tipoEnV3($datos['tipo']),
            'name' => trim((string) ($datos['nombre'] ?? '')) ?: GastoDelNegocio::TIPOS[$datos['tipo']],
            'amount' => $datos['monto'],
            'frequency' => GastoDelNegocio::frecuenciaEnV3($datos['frecuencia']),
            // Un fijo cuenta desde su mes: la luz de noviembre es de noviembre aunque se anote el 20.
            'starts_at' => $datos['frecuencia'] === GastoDelNegocio::MENSUAL
                ? now()->startOfMonth()->toDateString()
                : Carbon::parse($datos['fecha'] ?? now())->toDateString(),
        ]);

        return response()->json($this->comoSeVe($gasto->load('meses'), now()->format('Y-m')), 201);
    }

    /**
     * PUT negocio/gastos/{id} — { monto?, nombre?, solo_este_mes? }.
     * Con `solo_este_mes`, el valor cambia nada más este mes (el recibo que
     * vino distinto); sin él, cambia de aquí en adelante.
     */
    public function actualizarGasto(ActualizarGastoRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();

        $gasto = $this->delNegocio($request, $id);
        $periodo = now()->format('Y-m');

        DB::transaction(function () use ($datos, $gasto, $periodo) {
            if (! empty($datos['solo_este_mes']) && isset($datos['monto']) && $gasto->esMensual()) {
                GastoDelMes::updateOrCreate(
                    ['expense_id' => $gasto->id, 'period' => $periodo],
                    ['amount' => $datos['monto']],
                );

                return;
            }

            $gasto->fill(array_filter([
                'amount' => $datos['monto'] ?? null,
                'name' => isset($datos['nombre']) ? trim($datos['nombre']) : null,
            ], fn ($v) => $v !== null && $v !== ''))->save();
            // El valor nuevo manda desde este mes: el de solo este mes deja de valer.
            GastoDelMes::where('expense_id', $gasto->id)->where('period', $periodo)->delete();
        });

        return response()->json($this->comoSeVe($gasto->load('meses'), $periodo));
    }

    // Un fijo de meses atrás termina (`ends_at`) y no reescribe lo que costó; lo de este mes se borra.
    public function quitarGasto(Request $request, int $id): JsonResponse
    {
        $gasto = $this->delNegocio($request, $id);
        $esteMes = now()->startOfMonth();

        if ($gasto->esMensual() && $gasto->starts_at->lt($esteMes)) {
            $gasto->forceFill(['ends_at' => $esteMes->copy()->subDay()->toDateString()])->save();
        } else {
            DB::transaction(function () use ($gasto) {
                GastoDelMes::where('expense_id', $gasto->id)->delete();
                $gasto->delete();
            });
        }

        return response()->json(['message' => 'Gasto quitado.']);
    }

    private function delNegocio(Request $request, int $id): GastoDelNegocio
    {
        return GastoDelNegocio::where('business_id', $this->negocio($request))
            ->where('id', $id)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function comoSeVe(GastoDelNegocio $g, string $periodo): array
    {
        $delMes = $g->meses->firstWhere('period', $periodo);

        return [
            'gasto_id' => (int) $g->id,
            'tipo' => $g->tipo,
            'nombre' => $g->name,
            'monto' => (float) $g->amount,
            'monto_este_mes' => (float) ($delMes->amount ?? $g->amount),
            'cambiado_este_mes' => (bool) $delMes,
            'frecuencia' => $g->frecuencia,
            'desde' => $g->starts_at->toDateString(),
        ];
    }
}
