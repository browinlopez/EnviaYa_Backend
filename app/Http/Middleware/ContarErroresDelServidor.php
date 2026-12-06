<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Alertas\ContadorDeErrores;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Global y sin muestreo: la medida de latencia se puede apagar, el conteo de 5xx no.
class ContarErroresDelServidor
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        if ($respuesta->getStatusCode() >= 500) {
            ContadorDeErrores::anotar();
        }

        return $respuesta;
    }
}
