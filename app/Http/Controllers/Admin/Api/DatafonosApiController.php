<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\DatafonosDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Solo lectura: los datáfonos los guarda y asigna cada tienda; el panel los ve para soporte.
class DatafonosApiController extends Controller
{
    public function __construct(private readonly DatafonosDeLaTienda $datafonos) {}

    public function delNegocio(int $id): JsonResponse
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'El negocio no existe.');

        return response()->json(['data' => $this->datafonos->guardados($id)]);
    }

    public function delDomiciliario(int $id): JsonResponse
    {
        abort_unless(DB::table('couriers')->where('id', $id)->exists(), 404, 'El domiciliario no existe.');

        return response()->json(['data' => $this->datafonos->deDomiciliario($id)]);
    }
}
