<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Comercial\DarAccesoAlImpulsadorRequest;
use App\Http\Requests\Admin\CrearImpulsorRequest;
use App\Http\Requests\Admin\EditarImpulsorRequest;
use App\Models\Marketing\Promoter;
use App\Queries\ProspectosDelPanel;
use App\Services\Ajustes;
use App\Services\Comercial\AccesoDelImpulsador;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ImpulsoresApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rango = RangoDeFechas::opcional($request);
        $enRango = fn ($q, string $columna = 'created_at') => $rango ? $q->whereBetween($columna, $rango) : $q;

        $impulsadores = Promoter::query()
            ->withCount([
                'downloads' => fn ($q) => $enRango($q),
                'downloads as por_codigo' => fn ($q) => $enRango($q)->where('via', 'codigo'),
                'downloads as por_telefono' => fn ($q) => $enRango($q)->where('via', 'telefono'),
                'prospectos as captados' => fn ($q) => $enRango($q, 'captured_at'),
                'prospectos as convertidos' => fn ($q) => $enRango($q, 'captured_at')->whereNotNull('registered_at'),
                // La meta es del mes en curso, sea cual sea el rango que se mire.
                'downloads as del_mes' => fn ($q) => $q->where('created_at', '>=', Carbon::now('America/Bogota')->startOfMonth()),
            ])
            ->withSum(['downloads' => fn ($q) => $enRango($q)], 'amount')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Promoter $p) => $p->paraElPanel() + [
                'downloads' => (int) $p->downloads_count,
                'commission' => (int) ($p->downloads_sum_amount ?? 0),
                'captados' => (int) $p->getAttribute('captados'),
                'registrados_codigo' => (int) $p->getAttribute('por_codigo'),
                'registrados_telefono' => (int) $p->getAttribute('por_telefono'),
                'conversion' => ProspectosDelPanel::porcentaje((int) $p->getAttribute('convertidos'), (int) $p->getAttribute('captados')),
                'registrados_mes' => (int) $p->getAttribute('del_mes'),
                'created_at' => $p->created_at,
            ]);

        return response()->json([
            'impulsadores' => $impulsadores,
            'comision_por_descarga' => (int) Ajustes::valor('operacion.comision_impulsador'),
        ]);
    }

    public function store(CrearImpulsorRequest $request): JsonResponse
    {
        $datos = $request->validated();

        unset($datos['data_consent']);

        $impulsador = Promoter::create($this->sinBancoSiNoEsBanco($datos) + [
            'code' => Promoter::generarCodigo(),
            'status' => 1,
            'created_by' => $request->user()?->id,
            'data_consent_at' => now(),
        ]);

        return response()->json($impulsador->refresh()->paraElPanel(), 201);
    }

    // El código no cambia: ya está impreso en volantes; apagarlo (status 0) es lo que lo invalida.
    public function update(EditarImpulsorRequest $request, int $id): JsonResponse
    {
        $impulsador = Promoter::query()->findOrFail($id);
        $datos = $request->validated();

        if (array_key_exists('status', $datos)) {
            $datos['status'] = $datos['status'] ? 1 : 0;
        }

        $impulsador->fill($this->sinBancoSiNoEsBanco($datos))->save();

        return response()->json(['message' => 'Impulsador actualizado.'] + $impulsador->paraElPanel());
    }

    public function acceso(DarAccesoAlImpulsadorRequest $request, AccesoDelImpulsador $acceso, int $id): JsonResponse
    {
        $userId = $acceso->crear($id, $request->validated('email'), $request->validated('password'));

        return response()->json(['user_id' => $userId], 201);
    }

    // Nequi y Daviplata van al celular: al pasar a uno, el banco y el tipo de cuenta viejos sobran.
    /** @param array<string, mixed> $datos @return array<string, mixed> */
    private function sinBancoSiNoEsBanco(array $datos): array
    {
        if (array_key_exists('payout_method', $datos) && $datos['payout_method'] !== 'banco') {
            $datos['payout_bank'] = null;
            $datos['payout_account_type'] = null;
        }

        return $datos;
    }
}
