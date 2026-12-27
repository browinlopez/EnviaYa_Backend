<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\DatafonosDelDomiciliarioRequest;
use App\Http\Requests\Negocio\RenombrarDatafonoRequest;
use App\Services\DatafonosDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// La tienda nombra y reparte lo que VeciPa'Ya le asignó; agregar o quitar datáfonos no es suyo.
class DatafonosDelNegocioController extends Controller
{
    public function __construct(private readonly DatafonosDeLaTienda $datafonos) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->datafonos->listar($this->negocio($request)));
    }

    // Se queda la ruta para que el panel de antes reciba un motivo y no un 404.
    public function guardar(): JsonResponse
    {
        return $this->noEsDeLaTienda();
    }

    public function quitar(): JsonResponse
    {
        return $this->noEsDeLaTienda();
    }

    public function renombrar(RenombrarDatafonoRequest $request, int $id): JsonResponse
    {
        return response()->json($this->datafonos->renombrar($this->negocio($request), $id, $request->validated('name')));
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

    private function noEsDeLaTienda(): JsonResponse
    {
        return response()->json(['message' => 'Los datáfonos los asigna VeciPa\'Ya.'], 403);
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
