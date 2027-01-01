<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Queries\DeudaDelEquipo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// «Lo que te debe tu equipo»: una lista, de quien más debe a quien menos, con el total arriba.
class DeudaDelEquipoController extends Controller
{
    public function __construct(private readonly DeudaDelEquipo $deuda) {}

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->deuda->de((int) $request->attributes->get('busines_id'))]);
    }
}
