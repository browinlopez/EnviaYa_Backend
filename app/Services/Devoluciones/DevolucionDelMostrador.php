<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Order\OrdersSales;
use App\Queries\VentasDelNegocio;
use App\Services\PagoEnLinea;
use Illuminate\Support\Facades\DB;

// Devolver una venta del Mostrador: efectivo de la caja o, si no pagó en efectivo, transferencia.
class DevolucionDelMostrador
{
    public const DESTINOS = [RegistroDeLaDevolucion::EFECTIVO, RegistroDeLaDevolucion::TRANSFERENCIA];

    public function __construct(
        private readonly RegistroDeLaDevolucion $registro,
        private readonly CuentaDeLaDevolucion $cuenta,
        private readonly LoDevolvible $devolvible,
    ) {}

    /** @return array<string, mixed> */
    public function devolvible(OrdersSales $venta): array
    {
        $this->esDelMostrador($venta);

        return $this->devolvible->de($venta, $this->destinos($venta), $this->porDefecto($venta));
    }

    /**
     * @param  list<array{linea_id: int, cantidad: float, al_estante?: float|null}>  $lineas
     * @return array<string, mixed>
     */
    public function devolver(OrdersSales $venta, array $lineas, string $motivo, ?string $nota, ?string $destino, int $quien): array
    {
        $this->esDelMostrador($venta);
        $destino ??= $this->porDefecto($venta);

        if (! in_array($destino, $this->destinos($venta), true)) {
            throw new DevolucionNoPermitida($this->sePuedeTransferir($venta)
                ? 'En el Mostrador se devuelve en efectivo de la caja o por transferencia.'
                : 'Pagó en efectivo: lo devuelto sale de la caja.');
        }

        $hecho = DB::transaction(fn () => $this->registro->registrar($venta, $lineas, $destino, $motivo, $nota, $quien));

        return $this->devolvible->respuesta($hecho, null);
    }

    // Pagó en efectivo: sale de la caja. Con QR o datáfono la plata no está en la caja: transferencia.
    public function porDefecto(OrdersSales $venta): string
    {
        return $this->sePuedeTransferir($venta) ? RegistroDeLaDevolucion::TRANSFERENCIA : RegistroDeLaDevolucion::EFECTIVO;
    }

    /** @return list<string> */
    public function destinos(OrdersSales $venta): array
    {
        return $this->sePuedeTransferir($venta) ? self::DESTINOS : [RegistroDeLaDevolucion::EFECTIVO];
    }

    // Lo que no entró a la caja vuelve por transferencia: QR, datáfono o la transferencia vieja.
    private function sePuedeTransferir(OrdersSales $venta): bool
    {
        return in_array($this->cuenta->venta($venta)->metodo, [...PagoEnLinea::DE_BOLD, VentasDelNegocio::TRANSFERENCIA], true);
    }

    private function esDelMostrador(OrdersSales $venta): void
    {
        if ($venta->channel !== 'pos') {
            throw new DevolucionNoPermitida('Esa venta no es del Mostrador.');
        }

        if ($venta->status !== 'completed') {
            throw new DevolucionNoPermitida('Solo se devuelve una venta ya cobrada.');
        }
    }
}
