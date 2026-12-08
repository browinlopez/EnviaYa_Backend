<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Services\ResidenciaDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// El conjunto sale de la sesión (middleware `conjunto`), nunca de la URL.
class ResidenciasController extends Controller
{
    public function __construct(private readonly ResidenciaDelConjunto $residencias) {}

    public function porConfirmar(Request $request): JsonResponse
    {
        $filas = $this->residencias->porConfirmar((int) $request->attributes->get('complex_id'));

        return response()->json([
            'data' => $filas,
            'total' => $filas->count(),
            'truncado' => $filas->count() >= ResidenciaDelConjunto::TOPE,
        ]);
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        return $this->decidir($request, $id, ComplexUnitMembership::CONFIRMADA, 'Listo: ya puede autorizar visitas.');
    }

    // Sirve igual para la que espera y para quitar a quien ya estaba confirmado.
    public function rechazar(Request $request, int $id): JsonResponse
    {
        return $this->decidir($request, $id, ComplexUnitMembership::RECHAZADA, 'Listo: ya no puede autorizar visitas.');
    }

    private function decidir(Request $request, int $id, string $estado, string $mensaje): JsonResponse
    {
        $membresia = $this->residencias->decidir(
            (int) $request->attributes->get('complex_id'),
            $id,
            $estado,
            (int) $request->user()->user_id,
        );

        if (! $membresia) {
            return response()->json(['message' => 'Ese residente no está en tu conjunto.'], 404);
        }

        return response()->json([
            'message' => $mensaje,
            'address_id' => $id,
            'residency_state' => ComplexUnitMembership::EN_LA_API[$membresia->confirmation_status],
        ]);
    }
}
