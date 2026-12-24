<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Negocios\AdministradorDeLaTienda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// El formulario manda el producto entero: al administrador se le ignora el precio, no se rechaza.
class SinPrecioDelDueno
{
    public function handle(Request $request, Closure $next, string ...$campos): Response
    {
        if (AdministradorDeLaTienda::esAdministrador($request)) {
            foreach ($campos as $campo) {
                $request->json()->remove($campo);
                $request->request->remove($campo);
                $request->query->remove($campo);
            }
        }

        return $next($request);
    }
}
