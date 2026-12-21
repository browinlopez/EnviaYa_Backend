<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Area;
use App\Models\User;
use App\Support\PanelModules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Cada reporte tiene su llave; el informe, que junta varios, pide al menos una y trae solo esas.
class EnsureReportAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $propios = self::reportesDe($request->user());
        $tipo = $request->route('kind');

        // Un tipo que no existe sigue de largo: el controlador contesta 404 como siempre.
        $permitido = $tipo === null || ! isset(PanelModules::REPORTES[$tipo])
            ? $propios !== []
            : in_array($tipo, $propios, true);

        return $permitido ? $next($request) : response()->json(['message' => 'Ese reporte no es de tu área.'], 403);
    }

    /** @return list<string> los tipos de reporte que abre el área de esta persona */
    public static function reportesDe(?User $usuario): array
    {
        $area = $usuario?->area;
        if (! $area || (int) $area->state !== 1) {
            return [];
        }

        $permisos = $area->permisos($usuario->access_level ?? Area::NIVEL_GESTOR);

        return array_keys(array_filter(PanelModules::REPORTES, fn (string $m) => (bool) ($permisos[$m]['view'] ?? false)));
    }
}
