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
            ->map(fn (Promoter $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'phone' => $p->phone,
                'email' => $p->email,
                'code' => $p->code,
                'status' => (int) $p->status,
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

        $impulsador = Promoter::create([
            'name' => $datos['name'],
            'phone' => $datos['phone'] ?? null,
            'email' => $datos['email'] ?? null,
            'code' => Promoter::generarCodigo(),
            'status' => 1,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json([
            'id' => $impulsador->id,
            'name' => $impulsador->name,
            'code' => $impulsador->code,
        ], 201);
    }

    // El código no cambia: ya está impreso en volantes; apagarlo (status 0) es lo que lo invalida.
    public function update(EditarImpulsorRequest $request, int $id): JsonResponse
    {
        $impulsador = Promoter::query()->findOrFail($id);
        $datos = $request->validated();

        if (array_key_exists('status', $datos)) {
            $datos['status'] = $datos['status'] ? 1 : 0;
        }

        $impulsador->fill($datos)->save();

        return response()->json([
            'message' => 'Impulsador actualizado.',
            'id' => $impulsador->id,
            'name' => $impulsador->name,
            'phone' => $impulsador->phone,
            'email' => $impulsador->email,
            'code' => $impulsador->code,
            'status' => (int) $impulsador->status,
        ]);
    }
}
