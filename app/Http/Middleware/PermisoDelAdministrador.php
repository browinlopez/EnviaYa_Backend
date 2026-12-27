<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Negocios\AdministradorDeLaTienda;
use App\Services\Negocios\PermisosDelAdministrador;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Después de `negocio` o `como-la-tienda`: lo que el dueño no le dio al administrador no responde.
class PermisoDelAdministrador
{
    public function handle(Request $request, Closure $next, ?string $clave = null): Response
    {
        if (! AdministradorDeLaTienda::esAdministrador($request)) {
            return $next($request);
        }

        $claves = $clave !== null ? [$clave]
            : PermisosDelAdministrador::clavesDeLaRuta($request->method(), (string) $request->route()?->uri());

        if ($claves !== [] && array_intersect($claves, PermisosDelAdministrador::deLaPeticion($request)) === []) {
            return response()->json([
                'message' => 'El dueño de la tienda no te dio permiso para entrar aquí.',
                'code' => 'sin_permiso',
                'permiso' => $claves[0],
            ], 403);
        }

        return $next($request);
    }
}
