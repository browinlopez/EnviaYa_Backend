<?php

declare(strict_types=1);

namespace App\Http\Controllers\Buyer;

use App\Http\Controllers\Controller;
use App\Services\Devoluciones\SaldoAFavor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// El saldo a favor del comprador, siempre el de la sesión: nadie pregunta por el de otro.
class MiSaldoAFavorController extends Controller
{
    // Mientras no se pueda gastar al pagar, la app lo enseña apagado y con el motivo.
    public const AUN_NO = 'Pronto vas a poder usarlo al pagar en esta tienda.';

    public function __construct(private readonly SaldoAFavor $saldos) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['saldos' => $this->saldos->delCliente((int) $request->user()->user_id)]);
    }

    public function enTienda(Request $request, int $negocioId): JsonResponse
    {
        $userId = (int) $request->user()->user_id;
        $saldo = $this->saldos->saldo($negocioId, $userId);

        return response()->json([
            'busines_id' => $negocioId,
            'saldo' => $saldo,
            'puede_usar' => false,
            'motivo' => $saldo > 0 ? self::AUN_NO : 'No tienes saldo a favor en esta tienda.',
            'movimientos' => $this->saldos->movimientos($negocioId, $userId),
        ]);
    }
}
