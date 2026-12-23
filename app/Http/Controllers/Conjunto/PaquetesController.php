<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\EntregarPaqueteRequest;
use App\Http\Requests\Conjunto\RegistrarPaqueteRequest;
use App\Models\Conjunto\ComplexPackage;
use App\Services\Conjuntos\PaquetesDeLaPorteria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// Los paquetes los mueven el celador en turno y el administrador; cada conjunto ve solo los suyos.
class PaquetesController extends Controller
{
    private const ESTADOS = [ComplexPackage::EN_PORTERIA, ComplexPackage::ENTREGADO, ComplexPackage::DEVUELTO];

    public function __construct(private readonly PaquetesDeLaPorteria $paquetes) {}

    public function index(Request $request): JsonResponse
    {
        $estado = in_array($request->query('estado'), self::ESTADOS, true) ? (string) $request->query('estado') : null;
        $busca = trim((string) $request->query('busca', '')) ?: null;
        $complexId = (int) $request->attributes->get('complex_id');

        return response()->json([
            'data' => $this->paquetes->lista($complexId, $estado, $busca),
            'en_porteria' => ComplexPackage::where('complex_id', $complexId)->where('status', ComplexPackage::EN_PORTERIA)->count(),
        ]);
    }

    public function registrar(RegistrarPaqueteRequest $request): JsonResponse
    {
        try {
            $paquete = $this->paquetes->registrar(
                (int) $request->attributes->get('complex_id'), (int) $request->user()->user_id,
                $request->validated(), $request->file('photo'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $paquete->notified_count > 0 ? 'Registrado. Ya le avisamos al apartamento.'
                : 'Registrado. Nadie de ese apartamento tiene la app: avísales por citófono.',
            'id' => (int) $paquete->id,
            'notified_count' => $paquete->notified_count,
        ], 201);
    }

    public function entregar(EntregarPaqueteRequest $request, int $id): JsonResponse
    {
        return $this->cerrar($request, $id, ComplexPackage::ENTREGADO, (string) $request->validated('delivered_to'), 'Entregado.');
    }

    // Lo que la transportadora se lleva de vuelta: queda en el libro y no se avisa como entregado.
    public function devolver(Request $request, int $id): JsonResponse
    {
        return $this->cerrar($request, $id, ComplexPackage::DEVUELTO, 'Transportadora', 'Marcado como devuelto.');
    }

    private function cerrar(Request $request, int $id, string $estado, string $aQuien, string $mensaje): JsonResponse
    {
        try {
            $paquete = $this->paquetes->cerrar((int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id, $estado, $aQuien);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $paquete
            ? response()->json(['message' => $mensaje, 'status' => $paquete->status])
            : response()->json(['message' => 'Ese paquete no es de tu conjunto.'], 404);
    }
}
