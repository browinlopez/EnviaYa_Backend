<?php

declare(strict_types=1);

namespace App\Http\Controllers\Referidos;

use App\Http\Controllers\Controller;
use App\Services\BilleteraDeDomicilios;
use App\Services\ProgramaDeReferidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferidosController extends Controller
{
    public function __construct(
        private readonly ProgramaDeReferidos $referidos,
        private readonly BilleteraDeDomicilios $billetera,
    ) {}

    public function mio(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->getKey();

        $resumen = $this->referidos->resumen($userId);

        return response()->json($resumen + [
            'activo' => $this->referidos->activo(),
            'saldo_domicilios' => $this->billetera->saldo($userId),
            'metas' => [
                ['amigos' => 1, 'domicilios' => 1],
                ['amigos' => 3, 'domicilios' => 2],
                ['amigos' => 5, 'domicilios' => 3],
                ['amigos' => 10, 'domicilios' => 5],
            ],
        ]);
    }
}
