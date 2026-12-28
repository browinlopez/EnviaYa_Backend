<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\DatafonoDelMostradorRequest;
use App\Http\Requests\Negocio\DatafonosDelDomiciliarioRequest;
use App\Http\Requests\Negocio\DomiciliariosDelDatafonoRequest;
use App\Http\Requests\Negocio\RenombrarDatafonoRequest;
use App\Services\DatafonosDeLaTienda;
use App\Services\Negocios\AdministradorDeLaTienda;
use App\Services\Negocios\BitacoraDelNegocio;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

    public function mostrador(DatafonoDelMostradorRequest $request, int $id): JsonResponse
    {
        $negocio = $this->negocio($request);
        $cambio = $this->datafonos->marcarMostrador($negocio, $id, $request->boolean('en_mostrador'));
        $this->anotar($request, $negocio, ['datafono' => $id] + $cambio);

        // La lista entera: marcar uno desmarca el anterior y el panel pinta las dos tarjetas.
        return response()->json($this->datafonos->listar($negocio));
    }

    public function domiciliarios(DomiciliariosDelDatafonoRequest $request, int $id): JsonResponse
    {
        $negocio = $this->negocio($request);

        try {
            $datafono = $this->datafonos->repartir($negocio, $id, $request->domiciliarios());
        } catch (ModelNotFoundException $e) {
            // También es RuntimeException: sin esto el datáfono de otra tienda saldría como un 422.
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->anotar($request, $negocio, ['datafono' => $id, 'todos' => $request->boolean('todos'),
            'domiciliarios' => array_column($datafono['domiciliarios'], 'id')]);

        return response()->json($datafono);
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

    // Lo del administrador ya lo anota su middleware; lo del dueño se deja escrito aquí.
    /** @param array<string, mixed> $detalle */
    private function anotar(Request $request, int $negocio, array $detalle): void
    {
        if (! AdministradorDeLaTienda::esAdministrador($request)) {
            BitacoraDelNegocio::anotarDelDueno($request, $negocio, $detalle);
        }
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
