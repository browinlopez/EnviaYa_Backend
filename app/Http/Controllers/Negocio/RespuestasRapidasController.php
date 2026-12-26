<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\Chat\GuardarRespuestaRapida;
use App\Services\Chat\RespuestasRapidas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Las respuestas rápidas del chat del negocio: las leen el panel y la app del tendero.
class RespuestasRapidasController extends Controller
{
    public function __construct(private readonly RespuestasRapidas $respuestas) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->respuestas->de($this->negocio($request)));
    }

    public function crear(GuardarRespuestaRapida $request): JsonResponse
    {
        $negocio = $this->negocio($request);

        // Un atajo sin fin deja de ser atajo: el tope frena una lista que nadie leería.
        if ($this->respuestas->cuantas($negocio) >= RespuestasRapidas::MAXIMO) {
            return response()->json([
                'message' => 'Ya tienes '.RespuestasRapidas::MAXIMO.' respuestas. Quita alguna para agregar otra.',
            ], 422);
        }

        /** @var array{texto: string, orden?: int|null, activa?: bool|null} $datos */
        $datos = $request->validated();

        return response()->json([
            'data' => $this->respuestas->crear($negocio, $datos, $this->autor($request)),
            'message' => 'Respuesta guardada.',
        ], 201);
    }

    public function editar(GuardarRespuestaRapida $request, int $id): JsonResponse
    {
        /** @var array{texto?: string, orden?: int|null, activa?: bool|null} $datos */
        $datos = $request->validated();
        $respuesta = $this->respuestas->editar($this->negocio($request), $id, $datos, $this->autor($request));

        return $respuesta === null
            ? response()->json(['message' => 'Esa respuesta no está en tu negocio.'], 404)
            : response()->json(['data' => $respuesta, 'message' => 'Respuesta guardada.']);
    }

    public function retirar(Request $request, int $id): JsonResponse
    {
        return $this->respuestas->retirar($this->negocio($request), $id, $this->autor($request))
            ? response()->json(['message' => 'Respuesta quitada.'])
            : response()->json(['message' => 'Esa respuesta no está en tu negocio.'], 404);
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }

    private function autor(Request $request): ?int
    {
        $id = $request->user()?->getKey();

        return $id === null ? null : (int) $id;
    }
}
