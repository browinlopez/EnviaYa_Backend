<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Queries\EmpleadoComoClienteDeLaTienda;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// «Como cliente» en la ficha del empleado; también de quien ya salió, porque su deuda sigue viva.
class EmpleadoComoClienteController extends Controller
{
    public function __construct(private readonly EmpleadoComoClienteDeLaTienda $ficha, private readonly RolesDelUsuario $roles) {}

    public function delEquipo(Request $request, int $userId): JsonResponse
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        $es = DB::table('business_memberships')->where('user_id', $userId)->where('business_id', $negocioId)
            ->where('role_id', $this->roles->idDelRol('business', 'manager'))->exists();

        abort_unless($es, 404, 'Esa persona no es de tu equipo en esta tienda.');

        return response()->json(['data' => $this->ficha->de($negocioId, $userId)]);
    }

    public function delDomiciliario(Request $request, int $id): JsonResponse
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        $userId = DB::table('business_couriers as bc')->join('couriers as c', 'c.id', '=', 'bc.courier_id')
            ->where('bc.business_id', $negocioId)->where('bc.courier_id', $id)->value('c.user_id');

        abort_if($userId === null, 404, 'Ese domiciliario no está vinculado a tu negocio.');

        return response()->json(['data' => $this->ficha->de($negocioId, (int) $userId)]);
    }
}
