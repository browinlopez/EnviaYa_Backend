<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Pesos;
use Illuminate\Support\Facades\DB;

/**
 * El bono de bienvenida del comprador (P4). Hoy entrega domicilios gratis: el
 * de su primera compra y unos cuantos más por unos días. El 20% de descuento
 * de la primera compra queda pendiente (necesita un tipo de descuento nuevo).
 *
 * Apagado por defecto (`operacion.bono_bienvenida_activo`): mientras esté en
 * cero, `evaluar` no cambia nada y la economía del pedido se comporta igual
 * que siempre.
 */
class BonoDeBienvenida
{
    public function __construct(private readonly BilleteraDeDomicilios $billetera) {}

    public function activo(): bool
    {
        return (bool) Ajustes::valor('operacion.bono_bienvenida_activo');
    }

    public function esPrimeraCompra(int $userId): bool
    {
        $buyerId = DB::table('buyers')->where('user_id', $userId)->value('id');

        if ($buyerId === null) {
            return false;
        }

        // Ni el cancelado ni el borrador sin pagar gastan la bienvenida: el siguiente sigue siéndolo.
        return DB::table('sales')->where('buyer_id', $buyerId)->whereNotIn('status', ['cancelled', 'draft'])->doesntExist();
    }

    /**
     * Para la economía del pedido (solo lectura). Dice si el domicilio de este
     * pedido va gratis y si es la primera compra del comprador.
     *
     * @return array{gratis: bool, primera: bool}
     */
    public function evaluar(int $userId, bool $esRecogida): array
    {
        if (! $this->activo()) {
            return ['gratis' => false, 'primera' => false];
        }

        $primera = $this->esPrimeraCompra($userId);

        $gratis = false;
        if (! $esRecogida) {
            $gratis = $primera || $this->billetera->saldo($userId) > 0;
        }

        return ['gratis' => $gratis, 'primera' => $primera];
    }

    // El % de la primera compra con su tope; lo que paga el cliente queda al 100 (`Pesos::rebaja`).
    public function descuento(float $subtotal): float
    {
        $bruto = min(
            (float) Ajustes::valor('operacion.bono_bienvenida_tope'),
            $subtotal * (float) Ajustes::valor('operacion.bono_bienvenida_porcentaje'),
        );

        return (float) Pesos::rebaja($subtotal, $bruto);
    }

    /**
     * Tras crear el pedido: otorga los créditos de la primera compra y gasta
     * uno cuando el domicilio gratis salió de la billetera.
     */
    public function registrar(int $userId, int $saleId, bool $primera, bool $consumir): void
    {
        if (! $this->activo()) {
            return;
        }

        if ($primera) {
            $this->billetera->otorgar(
                $userId,
                (int) Ajustes::valor('operacion.bono_bienvenida_domicilios_gratis'),
                (int) Ajustes::valor('operacion.bono_bienvenida_dias'),
                'bienvenida',
                $saleId,
            );

            return;
        }

        if ($consumir) {
            $this->billetera->consumir($userId, $saleId);
        }
    }
}
