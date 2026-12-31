<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Services\Conjuntos\ContabilidadDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// En qué se gasta la plata del conjunto, si la administración lo comparte.
class CuentasDelVecinoController extends Controller
{
    public function index(Request $request, ContabilidadDelConjunto $cuentas): JsonResponse
    {
        return response()->json(['data' => $cuentas->delVecino($request->attributes->get(ViveEnElConjunto::ATRIBUTO)->complexId)]);
    }
}
