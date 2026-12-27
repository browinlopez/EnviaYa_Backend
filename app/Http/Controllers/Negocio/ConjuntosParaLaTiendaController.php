<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\BuscarConjuntosRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Los conjuntos activos para que la tienda diga en cuál queda: solo id y nombre.
class ConjuntosParaLaTiendaController extends Controller
{
    public function index(BuscarConjuntosRequest $request): JsonResponse
    {
        $buscar = trim((string) $request->validated('buscar', ''));

        $conjuntos = DB::table('residential_complexes')
            ->where('status', 1)
            ->when($buscar !== '', fn ($q) => $q->where('name', 'ilike', '%'.addcslashes($buscar, '%_\\').'%'))
            ->orderBy('name')
            ->limit(300)
            ->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name]);

        return response()->json(['data' => $conjuntos]);
    }
}
