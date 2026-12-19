<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Buyer\DeliveryCredit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Los domicilios gratis que un comprador tiene guardados. Un crédito vale un
 * domicilio: deja la tarifa en cero y la cubre el subsidio de la plataforma,
 * nunca el reparto del domiciliario.
 */
class BilleteraDeDomicilios
{
    /** @return Builder<DeliveryCredit> */
    private function vigentes(int $userId)
    {
        return DeliveryCredit::where('user_id', $userId)
            ->where('status', 1)
            ->whereNull('used_sale_id')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()));
    }

    public function saldo(int $userId): int
    {
        return $this->vigentes($userId)->count();
    }

    public function otorgar(int $userId, int $cantidad, ?int $dias, string $motivo, ?int $saleId = null): void
    {
        if ($cantidad <= 0) {
            return;
        }

        $vence = $dias !== null ? Carbon::now()->addDays($dias) : null;

        foreach (range(1, $cantidad) as $i) {
            DeliveryCredit::create([
                'user_id' => $userId,
                'reason' => $motivo,
                'granted_sale_id' => $saleId,
                'expires_at' => $vence,
                'status' => 1,
            ]);
        }
    }

    public function consumir(int $userId, int $saleId): bool
    {
        $credito = $this->vigentes($userId)->orderBy('id')->lockForUpdate()->first();

        if ($credito === null) {
            return false;
        }

        $credito->update(['used_sale_id' => $saleId, 'used_at' => Carbon::now()]);

        return true;
    }

    // Pedido cancelado: el domicilio gratis que gastó vuelve a la billetera con su vencimiento.
    public function devolverDe(int $saleId): int
    {
        return DeliveryCredit::where('used_sale_id', $saleId)->update(['used_sale_id' => null, 'used_at' => null]);
    }

    // Lo que el pedido regaló y aún no se usa se anula: pedir y cancelar no deja créditos.
    public function revocarOtorgadosPor(int $saleId): int
    {
        return DeliveryCredit::where('granted_sale_id', $saleId)
            ->whereNull('used_sale_id')
            ->where('status', 1)
            ->update(['status' => 0]);
    }
}
