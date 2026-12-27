<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use Illuminate\Support\Facades\DB;

// El tendero ya le transfirió al cliente lo devuelto del Mostrador: se marca hecha y se cierra.
class TransferenciaDeLaTienda
{
    public function __construct(private readonly RegistroDeLaDevolucion $registro) {}

    // Devuelve null si la devolución no es de esta tienda: el panel responde 404.
    public function marcar(int $negocioId, int $devolucionId, ?string $comprobante): ?string
    {
        return DB::transaction(function () use ($negocioId, $devolucionId, $comprobante) {
            $devolucion = DB::table('returns')->where('id', $devolucionId)->where('business_id', $negocioId)
                ->lockForUpdate()->first(['id']);

            if ($devolucion === null) {
                return null;
            }

            $pendientes = DB::table('payment_refunds')->where('return_id', $devolucionId)->where('status', 'pending')
                ->where('provider_refund_id', 'like', RegistroDeLaDevolucion::POR_LA_TIENDA.'%')
                ->lockForUpdate()->pluck('id');

            if ($pendientes->isEmpty()) {
                throw new DevolucionNoPermitida('Esta devolución no está pendiente de transferir.');
            }

            // El soporte va en la marca, como la referencia de la devolución a mano del equipo.
            $marca = RegistroDeLaDevolucion::POR_LA_TIENDA.$devolucionId
                .($comprobante !== null && trim($comprobante) !== '' ? ':'.mb_substr(trim($comprobante), 0, 80) : '');
            DB::table('payment_refunds')->whereIn('id', $pendientes)
                ->update(['status' => 'succeeded', 'provider_refund_id' => $marca, 'confirmed_at' => now()]);

            return $this->registro->cerrarSiYa($devolucionId);
        });
    }
}
