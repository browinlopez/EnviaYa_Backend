<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Services\Conjuntos\CarteraDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// El estado de cuenta del apartamento de quien pide, si le corresponde verlo.
class CarteraDelVecinoController extends Controller
{
    public function show(Request $request, CarteraDelConjunto $cartera): JsonResponse
    {
        return response()->json(['data' => $cartera->delVecino(
            $request->attributes->get(ViveEnElConjunto::ATRIBUTO), (int) $request->user()->getKey(),
        )]);
    }
}
