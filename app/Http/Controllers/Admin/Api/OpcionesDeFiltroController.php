<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Queries\OpcionesDeFiltro;
use Illuminate\Http\JsonResponse;

// Las listas de los filtros sin pedir los módulos de Negocios, Conjuntos ni Categorías.
class OpcionesDeFiltroController extends Controller
{
    public function __construct(private readonly OpcionesDeFiltro $opciones) {}

    public function reportes(): JsonResponse
    {
        return response()->json([
            'negocios' => $this->opciones->negocios(),
            'conjuntos' => $this->opciones->conjuntos(),
            'tipos_de_negocio' => $this->opciones->tiposDeNegocio(),
        ]);
    }

    public function ordenes(): JsonResponse
    {
        return response()->json(['negocios' => $this->opciones->negocios()]);
    }
}
