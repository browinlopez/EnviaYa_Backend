<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResidentesDelConjuntoAdminRequest;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Services\ResidenciaDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// La central confirma residentes donde el conjunto no tiene administrador en Aliados.
class ResidentesDelConjuntoController extends Controller
{
    public function __construct(private readonly ResidenciaDelConjunto $residencias) {}

    public function index(ResidentesDelConjuntoAdminRequest $request, int $id): JsonResponse
    {
        abort_if(! DB::table('residential_complexes')->where('id', $id)->exists(), 404, 'El conjunto no existe.');

        $estado = array_search($request->validated()['estado'] ?? null, ComplexUnitMembership::EN_LA_API, true);
        $filas = $this->residencias->delConjunto($id, $estado === false ? null : $estado);

        $conteo = DB::table('v_complex_active_residents')->where('complex_id', $id)
            ->groupBy('confirmation_status')->selectRaw('confirmation_status, count(*) as n')
            ->pluck('n', 'confirmation_status');

        return response()->json([
            'data' => $filas,
            'truncado' => $filas->count() >= ResidenciaDelConjunto::TOPE,
            'resumen' => collect(ComplexUnitMembership::EN_LA_API)
                ->mapWithKeys(fn ($api, $db) => [$api => (int) ($conteo[$db] ?? 0)]),
            // Con administrador activo, la decisión es suya: el panel lo dice antes de confirmar por él.
            'tiene_administrador' => DB::table('complex_staff')->where('complex_id', $id)
                ->where('role', ComplexStaff::DUENO)->where('is_active', true)->exists(),
        ]);
    }

    public function confirmar(Request $request, int $id, int $address): JsonResponse
    {
        return $this->decidir($request, $id, $address, ComplexUnitMembership::CONFIRMADA, 'Residencia confirmada.');
    }

    public function rechazar(Request $request, int $id, int $address): JsonResponse
    {
        return $this->decidir($request, $id, $address, ComplexUnitMembership::RECHAZADA, 'Residencia rechazada.');
    }

    private function decidir(Request $request, int $id, int $address, string $estado, string $mensaje): JsonResponse
    {
        $membresia = $this->residencias->decidir($id, $address, $estado, (int) $request->user()->getKey());

        if (! $membresia) {
            return response()->json(['message' => 'Esa dirección no es de un residente de este conjunto.'], 404);
        }

        return response()->json([
            'message' => $mensaje,
            'address_id' => $address,
            'residency_state' => ComplexUnitMembership::EN_LA_API[$membresia->confirmation_status],
        ]);
    }
}
