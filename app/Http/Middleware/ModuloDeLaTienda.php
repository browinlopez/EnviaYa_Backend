<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Negocios\ModulosDeLaTienda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Después de `negocio`: un módulo que VeciPa'Ya apagó a la tienda no responde ni llamado directo.
class ModuloDeLaTienda
{
    public function handle(Request $request, Closure $next, string $modulo): Response
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        if ($negocioId && ModulosDeLaTienda::apagado($negocioId, $modulo)) {
            return response()->json([
                'message' => 'Este módulo está apagado para tu tienda. Escríbenos si lo necesitas.',
                'code' => 'modulo_apagado',
            ], 403);
        }

        return $next($request);
    }
}
