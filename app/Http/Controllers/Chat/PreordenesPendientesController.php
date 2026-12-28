<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Models\Chat\Preorden;
use App\Services\PreordenDelChat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Lo que espera algo de alguien, para enseñarlo en el inicio hasta que se resuelva.
class PreordenesPendientesController extends Controller
{
    private const TOPE = 20;

    private const DIAS = 14;

    public function delComprador(Request $request)
    {
        $yo = (int) $request->user()->user_id;

        // Pendientes, más las que armaron venta pero su QR no se cobró: esas siguen por pagar.
        $filas = Preorden::with('lineas')
            ->where('buyer_user_id', $yo)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhereIn('sale_id', DB::table('sales as s')
                ->select('s.id')->where('s.status', 'draft')
                ->whereNotExists(fn ($p) => $p->from('payments')->whereColumn('payments.sale_id', 's.id')
                    ->where('payments.status', 'succeeded'))))
            ->where('updated_at', '>', now()->subDays(self::DIAS))
            ->orderByDesc('id')
            ->limit(self::TOPE * 3)
            ->get();

        $nombres = DB::table('businesses')->whereIn('id', $filas->pluck('business_id')->filter())->pluck('name', 'id');

        $lista = $filas->map(function (Preorden $f) use ($nombres) {
            $que = match (true) {
                $f->estado() === PreordenDelChat::CONFIRMADA, $f->sale_id !== null => 'por_pagar',
                // Por quién la armó la última vez: la que cambió el cliente espera a la tienda.
                $f->origin === 'negocio' => 'por_confirmar',
                default => 'esperando_al_negocio',
            };

            return $this->forma($f, $que, [
                'business_id' => (int) $f->business_id,
                'nombre' => $nombres[$f->business_id] ?? 'El negocio',
            ]);
        })->take(self::TOPE)->values();

        return response()->json(['data' => $lista]);
    }

    public function delNegocio(Request $request)
    {
        $filas = Preorden::with('lineas')
            ->where('business_id', (int) $request->attributes->get('busines_id'))
            ->where('status', 'pending')
            ->whereNull('confirmed_at')
            ->where('origin', 'cliente')
            ->where('updated_at', '>', now()->subDays(self::DIAS))
            ->orderBy('id')
            ->limit(self::TOPE)
            ->get();

        $clientes = DB::table('users')->whereIn('id', $filas->pluck('buyer_user_id')->filter())->pluck('name', 'id');

        $lista = $filas->map(fn (Preorden $f) => $this->forma($f, 'por_confirmar', [
            'user_id' => (int) $f->buyer_user_id,
            'nombre' => $clientes[$f->buyer_user_id] ?? 'Un cliente',
        ]))->values();

        return response()->json(['data' => $lista]);
    }

    /**
     * @param  array<string, mixed>  $con
     * @return array<string, mixed>
     */
    private function forma(Preorden $f, string $que, array $con): array
    {
        $tarjeta = PreordenDelChat::tarjeta((string) DB::table('messages')->where('id', $f->message_id)->value('content'));

        return [
            'chat_id' => (int) $f->chat_id,
            'message_id' => (int) $f->message_id,
            'preorden_id' => $f->id,
            'que' => $que,
            'con' => $con,
            'productos' => $f->lineas->count(),
            'total' => $tarjeta !== null ? (float) ($tarjeta['total'] ?? $f->total()) : $f->total(),
            'tarjeta' => $tarjeta ?? ['type' => 'preorder', 'items' => [], 'total' => $f->total()],
            'created_at' => $f->created_at?->toIso8601String(),
        ];
    }
}
