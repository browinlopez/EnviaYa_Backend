<?php

declare(strict_types=1);

namespace App\Services\Pagos;

use App\Services\PagoEnLinea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Bold cobró y su aviso no llegó: sin esto solo se confirma mientras el cliente mira la pantalla.
final class SaludDelAvisoDeBold
{
    /** @return array{sano: bool, horas: int, cobros: int, avisos: int, ultimo_aviso: ?string, minimo: int} */
    public function estado(): array
    {
        $horas = (int) config('alertas.aviso_bold.horas');
        $minimo = (int) config('alertas.aviso_bold.cobros_minimos');
        $desde = now()->subHours($horas);

        $cobros = DB::table('payments')->where('provider', PagoEnLinea::PROVEEDOR)
            ->where('status', 'succeeded')->where('created_at', '>=', $desde)->count();
        $avisos = DB::table('payment_events')->where('provider', PagoEnLinea::PROVEEDOR)
            ->where('received_at', '>=', $desde)->count();
        $ultimo = DB::table('payment_events')->where('provider', PagoEnLinea::PROVEEDOR)->max('received_at');

        return [
            // Con pocos cobros un día sin aviso no dice nada; con varios cobros y ninguno, el aviso está roto.
            'sano' => $avisos > 0 || $cobros < $minimo,
            'horas' => $horas,
            'cobros' => $cobros,
            'avisos' => $avisos,
            'ultimo_aviso' => $ultimo === null ? null : Carbon::parse($ultimo)->toIso8601String(),
            'minimo' => $minimo,
        ];
    }
}
