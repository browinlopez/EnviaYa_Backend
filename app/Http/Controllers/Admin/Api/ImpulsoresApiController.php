<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CrearImpulsorRequest;
use App\Http\Requests\Admin\EditarImpulsorRequest;
use App\Models\Marketing\Promoter;
use App\Services\Ajustes;
use Illuminate\Http\JsonResponse;

class ImpulsoresApiController extends Controller
{
    public function index(): JsonResponse
    {
        $impulsadores = Promoter::query()
            ->withCount('downloads')
            ->withSum('downloads', 'amount')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Promoter $p) => $p->paraElPanel() + [
                'downloads' => (int) $p->downloads_count,
                'commission' => (int) ($p->downloads_sum_amount ?? 0),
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
