<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AsignarDatafonoRequest;
use App\Services\DatafonosDeLaTienda;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// La cuenta de Bold es de VeciPa'Ya: aquí se le asigna o se le quita a cada tienda su datáfono.
class DatafonosApiController extends Controller
{
    public function __construct(private readonly DatafonosDeLaTienda $datafonos) {}

    public function deLaCuenta(): JsonResponse
    {
        return response()->json($this->datafonos->deLaCuenta());
    }

    public function delNegocio(int $id): JsonResponse
    {
        $this->exigirNegocio($id);

        return response()->json(['data' => $this->datafonos->guardados($id)]);
    }

    public function asignar(AsignarDatafonoRequest $request, int $id): JsonResponse
    {
        $this->exigirNegocio($id);

        try {
            [$datafono, $nuevo] = $this->datafonos->asignarATienda($id, (string) $request->validated('serial'),
                $request->validated('name'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $datafono], $nuevo ? 201 : 200);
    }

    public function quitar(int $id, int $datafonoId): JsonResponse
    {
        $this->exigirNegocio($id);

        try {
            $this->datafonos->quitarDeTienda($id, $datafonoId);
        } catch (ModelNotFoundException $e) {
            // También es RuntimeException: sin esto, un datáfono de otra tienda daría 422 y no 404.
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Le quitamos el datáfono a la tienda.']);
    }

    public function delDomiciliario(int $id): JsonResponse
    {
        abort_unless(DB::table('couriers')->where('id', $id)->exists(), 404, 'El domiciliario no existe.');

        return response()->json(['data' => $this->datafonos->deDomiciliario($id)]);
    }

    private function exigirNegocio(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'El negocio no existe.');
    }
}
