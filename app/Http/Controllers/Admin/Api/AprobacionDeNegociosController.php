<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoteDeIdsRequest;
use App\Http\Requests\Admin\MotivoDeModeracionRequest;
use App\Services\Negocios\AprobacionDelNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AprobacionDeNegociosController extends Controller
{
    public function __construct(private readonly AprobacionDelNegocio $aprobacion) {}

    public function aprobar(Request $request, int $id): JsonResponse
    {
        $motivo = DB::transaction(fn () => $this->aprobacion->aprobar($id, (int) $request->user()->getKey()));

        return $this->responder($motivo, 'Negocio aprobado: ya aparece en la app.');
    }

    public function rechazar(MotivoDeModeracionRequest $request, int $id): JsonResponse
    {
        $motivo = DB::transaction(fn () => $this->aprobacion->rechazar(
            $id,
            (int) $request->user()->getKey(),
            (string) $request->validated('motivo'),
        ));

        return $this->responder($motivo, 'Negocio rechazado.');
    }

    public function aprobarVarios(LoteDeIdsRequest $request): JsonResponse
    {
        $r = $this->aprobacion->aprobarVarios($request->ids(), (int) $request->user()->getKey());

        return response()->json([
            'message' => 'Se aprobaron '.count($r['aplicados']).' de '.count($request->ids()).'.',
            'applied' => count($r['aplicados']),
            'applied_ids' => $r['aplicados'],
            'failed' => $r['fallidos'],
        ]);
    }

    private function responder(?string $motivo, string $exito): JsonResponse
    {
        if ($motivo === null) {
            return response()->json(['message' => $exito]);
        }

        return response()->json(['message' => $motivo], $motivo === AprobacionDelNegocio::NO_EXISTE ? 404 : 409);
    }
}
