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

    // Lo que Bold da por perdido; cualquier otro estado puede acabar cobrando.
    private const RECHAZOS_FINALES = ['REJECTED', 'FAILED', 'VOIDED', 'EXPIRED', 'NOT_FOUND'];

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
        foreach ($this->referencias($pedido) as $referencia) {
            $consulta = $this->consultar($referencia, ['order_id' => $pedido->orderSales_id]);

            if ($consulta === null) {
                return self::SIN_RESPUESTA;
            }

            if (strtoupper((string) ($consulta['status'] ?? '')) === 'APPROVED') {
                $this->confirmarPedido($pedido, $consulta);

                return self::COBRADO;
            }
        }

        $this->soltar($pedido, 'Cobro en línea sin pagar después de una hora.');

        return self::SOLTADO;
    }

    // El reintento no vuelve a cobrar mientras un cobro cortado pueda haber salido.
    public function antesDeReintentar(OrdersSales $pedido): string
    {
        $dudas = false;

        foreach ($this->referencias($pedido) as $referencia) {
            $consulta = $this->consultar($referencia, ['order_id' => $pedido->orderSales_id]);
            $estado = strtoupper((string) ($consulta['status'] ?? ''));

            if ($estado === 'APPROVED') {
                $this->confirmarPedido($pedido, (array) $consulta);

                return self::COBRADO;
            }

            $dudas = $dudas || ! in_array($estado, self::RECHAZOS_FINALES, true);
        }

        if ($dudas) {
            return self::SIN_RESPUESTA;
        }

        // Quien reintenta está mirando la pantalla: el aviso del «no» le sobra.
        $this->soltar($pedido, 'Bold rechazó el cobro que se había cortado.', avisar: false);

        return self::SOLTADO;
    }

    /** @return list<string> */
    private function referencias(OrdersSales $pedido): array
    {
        return PaymentIntent::where('orderSales_id', $pedido->orderSales_id)
            ->orderByDesc('id')
            ->pluck('bold_reference_id')
            ->filter()
            ->map(fn ($r) => (string) $r)
            ->values()
            ->all();
    }

    private function soltar(OrdersSales $pedido, string $motivo, bool $avisar = true): void
    {
        $this->liberacion->liberar($pedido, new RuntimeException($motivo));

        // Si el pedido sí se soltó, el pago que esperaba respuesta ya no va a cobrar.
        if ($pedido->payment_state === OrdersSales::PAGO_RECHAZADO) {
            $cortados = Payment::where('orderSales_id', $pedido->orderSales_id)
                ->where('status', Payment::SIN_RESPUESTA)
                ->update(['status' => 'rejected']);

            if ($cortados > 0 && $avisar) {
                AvisoDelCobro::rechazado($pedido);
            }
        }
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
        $transaccion = $consulta['transaction_id'] ?? null;
        $aprobado = ['payment_status' => 1, 'status' => 'approved', 'payment_date' => now()];

        $pago = ($transaccion ? Payment::where('orderSales_id', $pedido->orderSales_id)
            ->where('provider_payment_id', $transaccion)->first() : null)
            ?? Payment::where('orderSales_id', $pedido->orderSales_id)
                ->where('status', Payment::SIN_RESPUESTA)->latest('payments_id')->first();

        if ($pago) {
            $pago->update($aprobado + ['provider_payment_id' => $pago->provider_payment_id ?? $transaccion]);
        } elseif ($transaccion) {
            // Un corte de antes de guardar el pago primero: sin fila el panel no lo ve ni se devuelve.
            Payment::create($aprobado + [
                'orderSales_id' => $pedido->orderSales_id, 'methods_id' => $pedido->methods_id,
                'provider' => 'bold', 'provider_payment_id' => $transaccion, 'amount' => $pedido->total,
                'subtotal' => $pedido->subtotal, 'domicilio' => $pedido->domicilio,
                'domiciliary_fee' => $pedido->domiciliary_fee, 'total' => $pedido->total,
                'provider_snapshot' => $consulta, 'state' => 1,
            ]);
        }

        ConfirmacionDePago::confirmar($pedido);
    }
}
