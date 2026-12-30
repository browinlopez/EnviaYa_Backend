<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Conjuntos\ModulosDelConjunto;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Va detrás de `conjunto`: lo apagado no responde aunque se escriba la ruta a mano.
class ModuloDelConjunto
{
    public function __construct(private readonly ModulosDelConjunto $modulos) {}

    public function handle(Request $request, Closure $next, string $modulo): Response
    {
        return $this->modulos->prendido((int) $request->attributes->get('complex_id'), $modulo)
            ? $next($request)
            : response()->json(['message' => 'Este módulo no está activo en tu conjunto.', 'reason' => 'modulo_apagado'], 403);
    }
}
