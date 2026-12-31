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

    public function handle(Request $request, Closure $next, string ...$modulos): Response
    {
        $id = (int) $request->attributes->get('complex_id');

        // Con varios basta uno: los coeficientes sirven para la asamblea y para la cuota.
        return collect($modulos)->contains(fn (string $m) => $this->modulos->prendido($id, $m))
            ? $next($request)
            : response()->json(['message' => ModulosDelConjunto::NO_HABILITADO, 'reason' => 'modulo_apagado'], 403);
    }
}
