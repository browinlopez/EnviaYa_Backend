<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Conjuntos\MiResidencia;
use App\Services\Conjuntos\ModulosDelConjunto;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Deja puesto el apartamento de quien pide: ningún controlador lo lee de lo que mande la app.
class ViveEnElConjunto
{
    public const ATRIBUTO = 'mi_residencia';

    public function __construct(private readonly ModulosDelConjunto $modulos) {}

    public function handle(Request $request, Closure $next, string $modulo): Response
    {
        $residencia = MiResidencia::de((int) $request->user()?->getKey());
        if (! $residencia?->confirmada()) {
            return response()->json([
                'message' => 'Esto es para quien vive en un conjunto y la administración ya lo confirmó.',
                'reason' => 'sin_residencia',
            ], 403);
        }
        if (! $this->modulos->prendido($residencia->complexId, $modulo)) {
            return response()->json(['message' => 'Tu conjunto no tiene activo este servicio.', 'reason' => 'modulo_apagado'], 403);
        }

        $request->attributes->set(self::ATRIBUTO, $residencia);

        return $next($request);
    }
}
