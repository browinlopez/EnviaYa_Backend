<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Area;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// `reportes` abre todos; `reportes.comercial`, solo el de la gerencia comercial.
class EnsureReportAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $comercial = $request->route('kind') === 'commercial'
            && $usuario?->area?->puedeVer('reportes.comercial', $usuario->access_level ?? Area::NIVEL_GESTOR);

        // Lo demás lo decide la guardia de siempre, con sus mismos mensajes.
        return app(EnsureModuleAccess::class)->handle($request, $next, $comercial ? 'reportes.comercial' : 'reportes');
    }
}
