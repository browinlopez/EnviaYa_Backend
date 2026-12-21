<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Comercial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Comercial\CaptarProspectoRequest;
use App\Models\Marketing\Promoter;
use App\Queries\ProspectosDelPanel;
use App\Services\Comercial\Captacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

// Lo que usa el impulsador desde el celular: anotar a quien visita y ver solo lo suyo.
class CaptacionController extends Controller
{
    public function __construct(
        private readonly Captacion $captacion,
        private readonly ProspectosDelPanel $prospectos,
    ) {}

    public function store(CaptarProspectoRequest $request): JsonResponse
    {
        $usuario = $request->user();
        abort_if(
            Promoter::where('user_id', $usuario->getKey())->where('status', 0)->exists(),
            403, 'Tu código de impulsador está apagado. Habla con la gerencia comercial.',
        );

        // El impulsador sale de la sesión: lo que mande el cuerpo no decide a quién se le paga.
        $datos = Arr::except($request->validated(), ['assigned_to', 'promoter_id']);
        [$prospecto, $duplicado] = $this->captacion->registrar($datos, $usuario);

        return response()->json(['prospecto' => $this->prospectos->paraQuienCapta($prospecto, $datos, $usuario), 'duplicado' => $duplicado], 201);
    }

    public function mias(Request $request): JsonResponse
    {
        return response()->json($this->prospectos->mias($request->user()));
    }

    public function conjuntos(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->query('search', ''));

        return response()->json(DB::table('residential_complexes')
            ->when($buscar !== '', fn ($q) => $q->where('name', 'ilike', "%{$buscar}%"))
            ->orderBy('name')->limit(500)->get(['id', 'name']));
    }
}
