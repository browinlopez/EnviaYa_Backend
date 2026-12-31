<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\ReportarPagoRequest;
use App\Services\Conjuntos\RecaudoDelConjunto;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Cómo se paga la administración y los pagos que envió el apartamento.
class RecaudoDelVecinoController extends Controller
{
    public function __construct(private readonly RecaudoDelConjunto $recaudo) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->recaudo->delVecino($request->attributes->get(ViveEnElConjunto::ATRIBUTO), (int) $request->user()->getKey())]);
    }

    public function store(ReportarPagoRequest $request): JsonResponse
    {
        try {
            $pago = $this->recaudo->reporta($request->attributes->get(ViveEnElConjunto::ATRIBUTO), (int) $request->user()->getKey(),
                $request->safe()->except('proofs'), array_values($request->file('proofs', [])));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Enviamos tu pago. Te avisamos cuando la administración lo confirme.', 'id' => $pago->id], 201);
    }
}
