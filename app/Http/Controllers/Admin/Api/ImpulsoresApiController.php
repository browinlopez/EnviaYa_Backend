<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Marketing\Promoter;
use App\Services\Ajustes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|string|email|max:255',
        ]);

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
}
