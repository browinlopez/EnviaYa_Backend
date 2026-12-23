<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CierreDelDiaRequest;
use App\Services\CierreDelDia;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** GET negocio/cierre-del-dia?fecha=YYYY-MM-DD — la caja del día ya contada. Ver `CierreDelDia`. */
class CierreDelDiaController extends Controller
{
    public function __invoke(CierreDelDiaRequest $request, CierreDelDia $cierre): JsonResponse
    {
        $fecha = $request->validated('fecha');

        return response()->json($cierre->de(
            (int) $request->attributes->get('busines_id'),
            $fecha ? Carbon::parse($fecha) : now(),
        ));
    }
}
