<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Conjunto\ComplexStaff;
use App\Models\User;
use App\Services\Negocios\AdministradorDeLaTienda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Al celador o administrador de tienda no se le atiende con la clave que otro le dio.
class ClaveProvisional
{
    public const RAZON = 'must_change_password';

    // El panel las necesita para llevar a la persona a «Crea tu clave».
    private const EXENTAS = ['v1/conjunto/me', 'v1/negocio/me'];

    public function handle(Request $request, Closure $next): Response
    {
        // El administrador se atiende a nombre del dueño: la marca es la de quien entró.
        $usuario = AdministradorDeLaTienda::quien($request);

        if (! $usuario
            || ! $usuario->must_change_password
            || ! $this->leDieronLaCuenta($request, $usuario)
            || in_array(trim($request->path(), '/'), self::EXENTAS, true)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'Antes de seguir, crea tu propia clave.',
            'reason' => self::RAZON,
        ], 403);
    }

    private function leDieronLaCuenta(Request $request, User $usuario): bool
    {
        return (int) $usuario->rol === ComplexStaff::ROL_CELADOR || AdministradorDeLaTienda::esAdministrador($request);
    }
}
