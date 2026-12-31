<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CambiarModuloDelConjuntoRequest;
use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Qué módulos tiene cada conjunto: el precio se acuerda por fuera, aquí se prenden y se apagan.
class ModulosDelConjuntoController extends Controller
{
    public function __construct(private readonly ModulosDelConjunto $modulos) {}

    public function index(int $id): JsonResponse
    {
        $this->queExista($id);

        return response()->json(['data' => $this->modulos->paraElPanel($id)]);
    }

    public function cambiar(CambiarModuloDelConjuntoRequest $request, int $id): JsonResponse
    {
        $this->queExista($id);
        $modulo = (string) $request->validated('module');
        $prendido = $request->boolean('enabled');
        if ($prendido && ModulosDelConjunto::enRevision($modulo)) {
            return response()->json(['message' => ModulosDelConjunto::CATALOGO[$modulo]['nombre'].' no se puede prender: falta la revisión del abogado.'], 409);
        }
        $necesita = ModulosDelConjunto::CATALOGO[$modulo]['necesita'] ?? null;
        if ($prendido && $necesita !== null && ! $this->modulos->prendido($id, $necesita)) {
            return response()->json(['message' => 'Prende primero '.ModulosDelConjunto::CATALOGO[$necesita]['nombre'].'.'], 409);
        }
        $this->modulos->cambiar($id, $modulo, $prendido, (int) $request->user()->getKey());

        return response()->json([
            'message' => ModulosDelConjunto::CATALOGO[$modulo]['nombre'].($prendido ? ': prendido.' : ': apagado.'),
            'data' => $this->modulos->paraElPanel($id),
        ]);
    }

    private function queExista(int $id): void
    {
        abort_unless(DB::table('residential_complexes')->where('id', $id)->exists(), 404, 'Conjunto no encontrado.');
    }
}
