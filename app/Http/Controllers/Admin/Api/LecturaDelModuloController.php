<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\Reportes\LecturaDeModulos;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

// Lo que dicen las cifras de cada módulo; cinco minutos en caché: se pide al abrir la pantalla.
class LecturaDelModuloController extends Controller
{
    public function __invoke(string $modulo, LecturaDeModulos $lecturas): JsonResponse
    {
        abort_unless(array_key_exists($modulo, LecturaDeModulos::MODULOS), 404);

        $frases = Cache::remember("lectura-modulo:{$modulo}", 300, fn () => $lecturas->de($modulo));

        return response()->json(['lectura' => $frases]);
    }
}
