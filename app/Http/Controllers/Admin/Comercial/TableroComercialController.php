<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Comercial;

use App\Http\Controllers\Controller;
use App\Queries\ProspectosDelPanel;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TableroComercialController extends Controller
{
    public function __invoke(Request $request, ProspectosDelPanel $prospectos): JsonResponse
    {
        return response()->json($prospectos->resumen(...RangoDeFechas::de($request)));
    }
}
