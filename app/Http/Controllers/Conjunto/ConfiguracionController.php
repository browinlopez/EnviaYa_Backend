<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AlertaDelConjuntoRequest;
use App\Http\Requests\Conjunto\HorarioDeAvisosRequest;
use App\Models\Conjunto\ComplexNoticeSetting;
use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Lo que cada conjunto ajusta por su cuenta. Los módulos solo se ven: los prende VeciPa'Ya.
class ConfiguracionController extends Controller
{
    public function __construct(private readonly AlertasDelConjunto $alertas, private readonly ModulosDelConjunto $modulos) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->todo((int) $request->attributes->get('complex_id'))]);
    }

    public function horario(HorarioDeAvisosRequest $request): JsonResponse
    {
        return $this->guarda($request, fn (int $id) => $this->alertas->guardarHorario($id, $request->validated()), 'Horario guardado.');
    }

    public function alerta(AlertaDelConjuntoRequest $request, string $alerta): JsonResponse
    {
        return $this->guarda($request, fn (int $id) => $this->alertas->guardar($id, $alerta, $request->datos()), 'Alerta guardada.');
    }

    private function guarda(Request $request, callable $hacer, string $mensaje): JsonResponse
    {
        $id = (int) $request->attributes->get('complex_id');
        try {
            $hacer($id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => $mensaje, 'data' => $this->todo($id)]);
    }

    /** @return array<string, mixed> */
    private function todo(int $id): array
    {
        return [
            'modulos' => $this->modulos->paraElVecino($id),
            'horario' => ComplexNoticeSetting::de($id)->paraElPanel(),
            'alertas' => $this->alertas->lista($id),
        ];
    }
}
