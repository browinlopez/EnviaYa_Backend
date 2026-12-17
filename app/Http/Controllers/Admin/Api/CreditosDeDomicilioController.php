<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OtorgarCreditosRequest;
use App\Models\Buyer\DeliveryCredit;
use App\Services\BilleteraDeDomicilios;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Los domicilios gratis de un usuario: verlos, regalar por un reclamo y quitar uno mal dado.
class CreditosDeDomicilioController extends Controller
{
    public function __construct(private readonly BilleteraDeDomicilios $billetera) {}

    public function index(int $id): JsonResponse
    {
        abort_if(! DB::table('users')->where('id', $id)->exists(), 404, 'El usuario no existe.');

        $creditos = DeliveryCredit::query()->where('user_id', $id)->orderByDesc('id')->limit(200)
            ->get(['id', 'reason', 'status', 'granted_sale_id', 'used_sale_id', 'used_at', 'expires_at', 'created_at'])
            ->map(fn (DeliveryCredit $c) => [
                'id' => (int) $c->id,
                'reason' => $c->reason,
                'granted_sale_id' => $c->granted_sale_id,
                'used_sale_id' => $c->used_sale_id,
                'used_at' => $c->used_at?->toIso8601String(),
                'expires_at' => $c->expires_at?->toIso8601String(),
                'created_at' => $c->created_at?->toIso8601String(),
                'estado' => $this->estado($c),
            ]);

        return response()->json(['saldo' => $this->billetera->saldo($id), 'creditos' => $creditos]);
    }

    public function store(OtorgarCreditosRequest $request, int $id): JsonResponse
    {
        abort_if(! DB::table('users')->where('id', $id)->exists(), 404, 'El usuario no existe.');

        $d = $request->validated();
        $this->billetera->otorgar($id, (int) $d['cantidad'], isset($d['dias']) ? (int) $d['dias'] : null, $d['motivo']);

        return response()->json([
            'message' => "{$d['cantidad']} domicilio(s) gratis otorgado(s).",
            'saldo' => $this->billetera->saldo($id),
        ], 201);
    }

    public function revocar(int $credit): JsonResponse
    {
        $c = DeliveryCredit::query()->find($credit);
        abort_if($c === null, 404, 'El crédito no existe.');

        if ($c->used_sale_id !== null) {
            return response()->json(['message' => 'Ese crédito ya se usó en un pedido: no se puede quitar.'], 422);
        }

        $c->update(['status' => 0]);

        return response()->json(['message' => 'Crédito revocado.', 'saldo' => $this->billetera->saldo((int) $c->user_id)]);
    }

    private function estado(DeliveryCredit $c): string
    {
        return match (true) {
            $c->used_sale_id !== null => 'usado',
            (int) $c->status !== 1 => 'revocado',
            $c->expires_at !== null && $c->expires_at->isPast() => 'vencido',
            default => 'vigente',
        };
    }
}
