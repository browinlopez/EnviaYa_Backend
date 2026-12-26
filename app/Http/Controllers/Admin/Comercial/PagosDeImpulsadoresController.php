<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Comercial;

use App\Exports\Impulsadores\CortesDeImpulsadoresExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Comercial\GenerarCortesRequest;
use App\Http\Requests\Admin\Comercial\PagarCorteRequest;
use App\Models\Marketing\PromoterPayout;
use App\Services\Comercial\PagosDeImpulsadores;
use App\Support\RangoDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PagosDeImpulsadoresController extends Controller
{
    public function __construct(private readonly PagosDeImpulsadores $pagos) {}

    public function index(Request $request): JsonResponse
    {
        $cortes = $this->filtrados($request)->orderByDesc('p.id')->limit(500)->get();

        return response()->json([
            'cortes' => $cortes,
            'totales' => [
                'pendiente' => (int) $cortes->where('status', 'pendiente')->sum('total'),
                'pagado' => (int) $cortes->where('status', 'pagado')->sum('total'),
            ],
        ]);
    }

    public function pendientes(Request $request): JsonResponse
    {
        [$desde, $hasta] = RangoDeFechas::de($request);

        return response()->json([
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            'impulsadores' => $this->pagos->pendientes($desde, $hasta),
        ]);
    }

    public function generar(GenerarCortesRequest $request): JsonResponse
    {
        $desde = Carbon::parse($request->validated('desde'), 'America/Bogota')->startOfDay();
        $hasta = Carbon::parse($request->validated('hasta'), 'America/Bogota')->endOfDay();
        $ids = $request->has('promoter_ids') ? array_map('intval', (array) $request->validated('promoter_ids')) : null;

        return response()->json($this->pagos->generar($desde, $hasta, $ids, $request->user()), 201);
    }

    public function show(int $id): JsonResponse
    {
        $corte = $this->base()->where('p.id', $id)->first();
        abort_if($corte === null, 404, 'Ese corte no existe.');

        // Del comprador solo la fecha y por dónde llegó: el corte se paga, no se audita a la persona.
        $descargas = DB::table('promoter_downloads')->where('payout_id', $id)->orderBy('created_at')
            ->get(['id', 'created_at', 'via', 'amount']);

        return response()->json(['corte' => $corte, 'descargas' => $descargas]);
    }

    public function pagar(PagarCorteRequest $request, int $id): JsonResponse
    {
        $this->pagos->pagar($id, $request->validated('reference'), $request->user());

        return response()->json(['corte' => $this->base()->where('p.id', $id)->first()]);
    }

    public function anular(Request $request, int $id): JsonResponse
    {
        $this->pagos->anular($id, $request->user());

        return response()->json(['corte' => $this->base()->where('p.id', $id)->first()]);
    }

    public function excel(Request $request): BinaryFileResponse
    {
        return Excel::download(
            new CortesDeImpulsadoresExport(
                $this->filtrados($request)->orderBy('p.id')->get(),
                RangoDeFechas::opcional($request),
                in_array($request->query('estado'), PromoterPayout::ESTADOS, true) ? $request->query('estado') : null,
            ),
            'cortes-impulsadores-'.now('America/Bogota')->toDateString().'.xlsx',
        );
    }

    private function filtrados(Request $request): Builder
    {
        $rango = RangoDeFechas::opcional($request);
        $estado = $request->query('estado');

        return $this->base()
            ->when(in_array($estado, PromoterPayout::ESTADOS, true), fn (Builder $q) => $q->where('p.status', $estado))
            ->when($request->integer('promoter_id'), fn (Builder $q, $v) => $q->where('p.promoter_id', $v))
            ->when($rango, fn (Builder $q, $r) => $q->whereBetween('p.created_at', $r));
    }

    private function base(): Builder
    {
        return DB::table('promoter_payouts as p')
            ->join('promoters as i', 'i.id', '=', 'p.promoter_id')
            ->leftJoin('users as g', 'g.id', '=', 'p.created_by')
            ->leftJoin('users as pg', 'pg.id', '=', 'p.paid_by')
            ->select([
                'p.id', 'p.promoter_id', 'i.name as promoter_name', 'i.code as promoter_code',
                'p.period_from', 'p.period_to', 'p.downloads_count', 'p.total', 'p.status',
                'p.document_type', 'p.document_number', 'p.payout_method', 'p.payout_bank', 'p.payout_account_type', 'p.payout_account',
                'p.created_by', 'g.name as created_by_name', 'p.created_at',
                'p.paid_by', 'pg.name as paid_by_name', 'p.paid_at', 'p.payment_reference', 'p.cancelled_at',
            ]);
    }
}
