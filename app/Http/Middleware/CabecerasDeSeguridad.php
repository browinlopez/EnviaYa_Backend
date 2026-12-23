<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Ni el proxy ni Laravel las ponían: sin ellas un navegador adivina tipos y deja enmarcar la API.
class CabecerasDeSeguridad
{
    private const CABECERAS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        foreach (self::CABECERAS as $nombre => $valor) {
            if (! $respuesta->headers->has($nombre)) {
                $respuesta->headers->set($nombre, $valor);
            }
        }

        // Los PDF de documentos se ven en un iframe del admin y de Aliados: solo el JSON va sin marcos.
        if (str_contains((string) $respuesta->headers->get('Content-Type'), 'json') && ! $respuesta->headers->has('X-Frame-Options')) {
            $respuesta->headers->set('X-Frame-Options', 'DENY');
        }

        // Solo en producción, que siempre va por HTTPS; sin subdominios, para no atar los que no lo tengan.
        if (app()->isProduction() && ! $respuesta->headers->has('Strict-Transport-Security')) {
            $respuesta->headers->set('Strict-Transport-Security', 'max-age=15552000');
        }

        return $respuesta;
    }
}
