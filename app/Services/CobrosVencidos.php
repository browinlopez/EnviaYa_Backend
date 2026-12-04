<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Negocio\VentaDeMostrador;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// Un QR, PSE o tarjeta que nadie terminó de pagar no aparta inventario ni cupón para siempre.
class CobrosVencidos
{
    // El QR de Bold vence en 10 minutos; una hora deja margen a PSE y a los avisos que tardan.
    public const MINUTOS = 60;

    public const COBRADO = 'cobrado';

    public const SOLTADO = 'soltado';

    public const SIN_RESPUESTA = 'sin_respuesta';

    private const LOTE = 200;

    public function __construct(
        private readonly BoldService $bold,
        private readonly LiberacionDelCobroFallido $liberacion,
        private readonly CobroDeMostradorConQr $mostrador,
    ) {}

    /** @return array<string, int> cuántos quedaron de cada forma */
    public function barrer(): array
    {
        $cuenta = [self::COBRADO => 0, self::SOLTADO => 0, self::SIN_RESPUESTA => 0];
        $limite = now()->subMinutes(self::MINUTOS);

        // El reintento reutiliza el pedido con un intento nuevo: el plazo corre desde el último.
        $pedidos = OrdersSales::where('payment_state', OrdersSales::ESPERANDO_PAGO)
            ->where('created_at', '<', $limite)
            ->whereNotExists(fn ($q) => $q->from('payment_intents as pi')
                ->whereColumn('pi.orderSales_id', 'orderssales.orderSales_id')
                ->where('pi.created_at', '>=', $limite)
                ->selectRaw('1'))
            ->orderBy('orderSales_id')
            ->limit(self::LOTE)
            ->get();

        foreach ($pedidos as $pedido) {
            $cuenta[$this->resolverPedido($pedido)]++;
        }

        $ventas = VentaDeMostrador::where('forma_de_pago', 'qr')
            ->where('estado_pago', 'esperando')
            ->where('created_at', '<', $limite)
            ->orderBy('venta_id')
            ->limit(self::LOTE)
            ->get();

        foreach ($ventas as $venta) {
            $cuenta[$this->resolverVenta($venta)]++;
        }

        return $cuenta;
    }

    // Se pregunta por cada intento: pudo pagar el QR del primero después de reintentar.
    private function resolverPedido(OrdersSales $pedido): string
    {
        $referencias = PaymentIntent::where('orderSales_id', $pedido->orderSales_id)
            ->orderByDesc('id')
            ->pluck('bold_reference_id')
            ->filter();

        foreach ($referencias as $referencia) {
            $consulta = $this->consultar((string) $referencia, ['order_id' => $pedido->orderSales_id]);

            if ($consulta === null) {
                return self::SIN_RESPUESTA;
            }

            if (strtoupper((string) ($consulta['status'] ?? '')) === 'APPROVED') {
                $this->confirmarPedido($pedido, $consulta);

                return self::COBRADO;
            }
        }

        $this->liberacion->liberar($pedido, new RuntimeException('Cobro en línea sin pagar después de una hora.'));

        return self::SOLTADO;
    }

    private function resolverVenta(VentaDeMostrador $venta): string
    {
        $consulta = $venta->bold_referencia
            ? $this->consultar((string) $venta->bold_referencia, ['venta_id' => $venta->venta_id])
            : [];

        if ($consulta === null) {
            return self::SIN_RESPUESTA;
        }

        if (strtoupper((string) ($consulta['status'] ?? '')) === 'APPROVED') {
            $this->mostrador->confirmar($venta);

            return self::COBRADO;
        }

        $this->mostrador->rechazar($venta);

        return self::SOLTADO;
    }

    // Null si Bold no contestó: se vuelve a preguntar en la siguiente vuelta.
    /** @param array<string, mixed> $contexto @return array<string, mixed>|null */
    private function consultar(string $referencia, array $contexto): ?array
    {
        try {
            return $this->bold->checkPayment($referencia);
        } catch (FalloDeLaPasarela $e) {
            if ($e->noExiste()) {
                return ['status' => 'NOT_FOUND'];
            }
            Log::warning('Bold no contestó por un cobro vencido', $contexto + ['codigo' => $e->codigo()]);
        } catch (ConnectionException $e) {
            Log::warning('Bold no contestó por un cobro vencido', $contexto + ['error' => $e->getMessage()]);
        }

        return null;
    }

    /** @param array<string, mixed> $consulta */
    private function confirmarPedido(OrdersSales $pedido, array $consulta): void
    {
        if (! empty($consulta['transaction_id'])) {
            Payment::where('orderSales_id', $pedido->orderSales_id)
                ->where('provider_payment_id', $consulta['transaction_id'])
                ->update(['payment_status' => 1, 'status' => 'approved', 'payment_date' => now()]);
        }

        ConfirmacionDePago::confirmar($pedido);
    }
}
