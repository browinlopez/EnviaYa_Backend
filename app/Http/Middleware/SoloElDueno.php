<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Negocios\AdministradorDeLaTienda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Después de `negocio`: salarios, ganancia, precios y equipo no le responden al administrador.
class SoloElDueno
{
    public function handle(Request $request, Closure $next): Response
    {
        if (AdministradorDeLaTienda::esAdministrador($request)) {
            return response()->json([
                'message' => 'Esto lo maneja solo el dueño del negocio.',
                'code' => 'solo_dueno',
            ], 403);
        }

        return $next($request);
    }
}
