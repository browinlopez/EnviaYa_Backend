<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Services\DesempenoDeDomiciliarios;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DesempenoDeDomiciliariosController extends Controller
{
    public function __construct(private readonly DesempenoDeDomiciliarios $desempeno) {}

    public function index(Request $request): JsonResponse
    {
        // La tienda la pone la sesión: con un id del cliente se vería la flota de otra.
        $datos = $this->desempeno->deLaTienda((int) $request->attributes->get('busines_id'));

        return response()->json(['message' => 'Desempeño de los domiciliarios'] + $datos);
    }
}
