<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\DatafonosDelDomiciliarioRequest;
use App\Http\Requests\Negocio\GuardarDatafonoRequest;
use App\Services\DatafonosDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// Los datáfonos Bold de la tienda y qué domiciliarios los llevan; uno puede ir en varios.
class DatafonosDelNegocioController extends Controller
{
    public function __construct(private readonly DatafonosDeLaTienda $datafonos) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->datafonos->listar($this->negocio($request)));
    }

    public function guardar(GuardarDatafonoRequest $request): JsonResponse
    {
        try {
            [$datafono, $nuevo] = $this->datafonos->guardar($this->negocio($request), (string) $request->validated('serial'),
                $request->validated('name'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($datafono, $nuevo ? 201 : 200);
    }

    public function quitar(Request $request, int $id): JsonResponse
    {
        $this->datafonos->quitar($this->negocio($request), $id);

        return response()->json(['message' => 'Quitamos el datáfono de tu tienda.']);
    }

    public function delDomiciliario(DatafonosDelDomiciliarioRequest $request, int $id): JsonResponse
    {
        try {
            $lista = $this->datafonos->asignar($this->negocio($request), $id,
                array_map('intval', (array) $request->validated('datafonos')));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $lista === null
            ? response()->json(['message' => 'Ese domiciliario no es de tu tienda.'], 404)
            : response()->json(['courier_id' => $id, 'datafonos' => $lista]);
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
