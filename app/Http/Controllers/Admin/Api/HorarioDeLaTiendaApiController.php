<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\HorarioDelNegocioController;
use App\Http\Requests\Negocio\RecibirPedidosRequest;
use App\Models\Business;
use App\Services\Negocios\PausaDelNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// La central ve y corrige el horario como la tienda: el mismo controlador, las mismas reglas.
class HorarioDeLaTiendaApiController extends Controller
{
    public function ver(Request $request, int $id): JsonResponse
    {
        return $this->comoLaTienda($request, $id, 'ver');
    }

    public function guardar(Request $request, int $id): JsonResponse
    {
        return $this->comoLaTienda($request, $id, 'guardar');
    }

    public function ponerExcepcion(Request $request, int $id): JsonResponse
    {
        return $this->comoLaTienda($request, $id, 'ponerExcepcion');
    }

    public function quitarExcepcion(Request $request, int $id, string $fecha): JsonResponse
    {
        return $this->comoLaTienda($request, $id, 'quitarExcepcion', ['fecha' => $fecha]);
    }

    public function recibiendo(RecibirPedidosRequest $request, int $id, PausaDelNegocio $pausa): JsonResponse
    {
        $datos = $request->validated();
        $pausa->poner($this->negocio($id), (bool) $datos['accepting_orders'], $datos['accepting_until'] ?? null);

        $respuesta = $this->comoLaTienda($request, $id, 'ver');
        $respuesta->setData(['message' => $datos['accepting_orders']
            ? 'La tienda vuelve a recibir pedidos.'
            : 'La tienda quedó en pausa.'] + $respuesta->getData(true));

        return $respuesta;
    }

    /** @param array<string, mixed> $parametros */
    private function comoLaTienda(Request $request, int $id, string $accion, array $parametros = []): JsonResponse
    {
        $negocio = $this->negocio($id);
        $request->attributes->set('negocio', $negocio);
        // Un FormRequest es copia de la petición: el controlador de la tienda lee la original.
        app('request')->attributes->set('negocio', $negocio);

        /** @var JsonResponse $respuesta */
        $respuesta = app()->call([app(HorarioDelNegocioController::class), $accion], $parametros);
        // La tienda no necesita ver hasta cuándo pausó; la central sí, para explicarlo.
        $hasta = $negocio->fresh()?->accepting_until?->toIso8601String();

        return $respuesta->setData($respuesta->getData(true) + ['pausa_hasta' => $hasta]);
    }

    private function negocio(int $id): Business
    {
        $negocio = Business::query()->find($id);
        abort_unless($negocio instanceof Business, 404, 'Negocio no encontrado.');

        return $negocio;
    }
}
