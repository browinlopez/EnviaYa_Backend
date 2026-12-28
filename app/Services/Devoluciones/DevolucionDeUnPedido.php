<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Order\OrdersSales;
use App\Models\Payment\PaymentRefund;
use App\Services\Avisos;
use App\Services\CreditoDeTienda;
use App\Services\DevolucionDelPedido;
use App\Support\Pesos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Devolver una parte de un pedido entregado: por defecto a saldo a favor; si prefiere, su plata.
class DevolucionDeUnPedido
{
    public const DESTINOS = [RegistroDeLaDevolucion::SALDO, RegistroDeLaDevolucion::MEDIO_ORIGINAL, RegistroDeLaDevolucion::EFECTIVO];

    public function __construct(
        private readonly RegistroDeLaDevolucion $registro,
        private readonly CuentaDeLaDevolucion $cuenta,
        private readonly LoDevolvible $devolvible,
        private readonly DevolucionDelPedido $bold,
        private readonly SaldoAFavor $saldo,
    ) {}

    /** @return array<string, mixed> */
    public function devolvible(OrdersSales $pedido): array
    {
        $this->esEntregado($pedido);

        return $this->devolvible->de($pedido, $this->destinos($pedido), $this->porDefecto($pedido));
    }

    /**
     * @param  list<array{linea_id: int, cantidad: float, al_estante?: float|null}>  $lineas
     * @return array<string, mixed>
     */
    public function devolver(OrdersSales $pedido, array $lineas, string $motivo, ?string $nota, ?string $destino, int $quien): array
    {
        $this->esEntregado($pedido);
        $destino ??= $this->porDefecto($pedido);

        if (! in_array($destino, $this->destinos($pedido), true)) {
            throw new DevolucionNoPermitida($this->esFiado($pedido)
                ? 'Pagó con fiado: lo devuelto se le baja de lo que debe.'
                : 'Lo devuelto va a saldo a favor, a su medio de pago o en efectivo de la caja.');
        }

        $hecho = DB::transaction(fn () => $this->registro->registrar($pedido, $lineas, $destino, $motivo, $nota, $quien));

        return $this->despues($pedido, $hecho);
    }

    // Tras el commit: Bold y el aviso al cliente; una pasarela caída no deshace la devolución.
    /**
     * @param  array{id: int, venta_id: int, monto: float, destino: string, estado: string, por_bold: list<int>, plan: array<string, mixed>}  $hecho
     * @return array<string, mixed>
     */
    public function despues(OrdersSales $pedido, array $hecho): array
    {
        $comoVa = null;
        foreach ($hecho['por_bold'] as $refundId) {
            $paso = $this->bold->pedirABold(PaymentRefund::findOrFail($refundId), 'Devolución del pedido #'.$pedido->id);
            $comoVa = $paso === 'manual' ? 'por_hacer_a_mano' : null;
        }
        $hecho['estado'] = (string) DB::table('returns')->where('id', $hecho['id'])->value('status');

        $userId = DB::table('buyers')->where('id', $pedido->buyer_id)->value('user_id');
        $saldo = $userId !== null ? $this->saldo->saldo((int) $pedido->business_id, (int) $userId) : null;
        $respuesta = $this->devolvible->respuesta($hecho, $hecho['destino'] === RegistroDeLaDevolucion::SALDO ? $saldo : null, $comoVa);
        $this->avisar($pedido, $userId === null ? null : (int) $userId, $respuesta);

        return $respuesta;
    }

    /** @return list<string> */
    public function destinos(OrdersSales $pedido): array
    {
        return $this->esFiado($pedido) ? [RegistroDeLaDevolucion::MEDIO_ORIGINAL] : self::DESTINOS;
    }

    public function porDefecto(OrdersSales $pedido): string
    {
        return $this->esFiado($pedido) ? RegistroDeLaDevolucion::MEDIO_ORIGINAL : RegistroDeLaDevolucion::SALDO;
    }

    private function esFiado(OrdersSales $pedido): bool
    {
        return $this->cuenta->venta($pedido)->metodo === CreditoDeTienda::METODO;
    }

    private function esEntregado(OrdersSales $pedido): void
    {
        if (! in_array($pedido->channel, OrdersSales::CANALES_DE_PEDIDO, true)) {
            throw new DevolucionNoPermitida('Ese no es un pedido de la app.');
        }

        // En camino se entrega primero y se devuelve lo que no quiso; el pedido entero va por la novedad.
        if ($pedido->status !== 'completed') {
            throw new DevolucionNoPermitida('Solo se devuelve una parte de un pedido ya entregado.');
        }
    }

    /** @param array<string, mixed> $respuesta */
    private function avisar(OrdersSales $pedido, ?int $userId, array $respuesta): void
    {
        if ($userId === null) {
            return;
        }

        $plata = Pesos::texto((float) $respuesta['monto']);
        $mensaje = match ($respuesta['como_va']) {
            'en_saldo' => "Te abonamos {$plata} de saldo a favor por la devolución del pedido #{$pedido->id}. Lo usas en tu próxima compra en esta tienda.",
            'devuelta_en_caja' => "La tienda te devolvió {$plata} en efectivo por el pedido #{$pedido->id}.",
            'rebajada_del_fiado' => "Te bajamos {$plata} de lo que debes en la tienda por el pedido #{$pedido->id}.",
            'solicitada' => DevolucionDelPedido::queDecirle('solicitada', (float) $respuesta['monto']),
            'anulada' => DevolucionDelPedido::queDecirle('anulada', (float) $respuesta['monto']),
            default => DevolucionDelPedido::queDecirle('manual', (float) $respuesta['monto']),
        };

        try {
            Avisos::para($userId, 'pedido_devolucion', (string) $mensaje, ['order_id' => (int) $pedido->id, 'devolucion_id' => $respuesta['devolucion_id']]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar la devolución', ['order_id' => $pedido->id, 'error' => $e->getMessage()]);
        }
    }
}
