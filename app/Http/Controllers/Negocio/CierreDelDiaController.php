<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CierreDelDiaRequest;
use App\Services\CierreDelDia;
use App\Services\Negocios\AdministradorDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** GET negocio/cierre-del-dia?fecha=YYYY-MM-DD — la caja del día ya contada. Ver `CierreDelDia`. */
class CierreDelDiaController extends Controller
{
    public function __invoke(CierreDelDiaRequest $request, CierreDelDia $cierre): JsonResponse
    {
        $fecha = $request->validated('fecha');

        // El cierre de hoy lo hace el administrador; los de otros días ya son historia del dueño.
        if ($fecha && AdministradorDeLaTienda::esAdministrador($request) && ! Carbon::parse($fecha)->isToday()) {
            return response()->json(['message' => 'Como administrador ves el cierre de hoy.', 'code' => 'solo_dueno'], 403);
        }

        return response()->json($cierre->de(
            (int) $request->attributes->get('busines_id'),
            $fecha ? Carbon::parse($fecha) : now(),
        ));
    }
}
