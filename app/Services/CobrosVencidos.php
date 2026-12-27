<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Support\CaducidadDelQr;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Un QR, PSE o tarjeta que nadie terminó de pagar no aparta inventario ni cupón para siempre.
class CobrosVencidos
{
    public const COBRADO = 'cobrado';

    public const VENCIDO = 'vencido';

    public const SIN_RESPUESTA = 'sin_respuesta';

    public function __construct(
        private readonly BoldService $bold,
        private readonly ConfirmacionDePago $confirmacion,
        private readonly CobroDeMostradorConQr $mostrador,
        private readonly LiberacionDelCobroFallido $liberacion,
        private readonly CobroEnLaPuertaConQr $puerta,
        private readonly CobroDeMostradorConDatafono $datafonoDelMostrador,
    ) {}

    // Margen sobre el vencimiento del QR: un pago hecho en el último segundo alcanza a llegar a Bold.
    public const MINUTOS_DE_GRACIA_DEL_QR = 2;

    // Pedidos escondidos y QR del mostrador con el cobro abierto desde antes del plazo de la pasarela.
    /** @return array<string, int> cuántos quedaron de cada forma */
    public function barrer(): array
    {
        $cuenta = [self::COBRADO => 0, self::VENCIDO => 0, self::SIN_RESPUESTA => 0];
        $pagos = Payment::query()
            ->join('sales as s', 's.id', '=', 'payments.sale_id')
            ->where('payments.status', 'pending')
            ->whereNotNull('payments.payment_intent_id')
            ->where('payments.created_at', '<', now()->subMinutes(DescuentoDeLaVenta::MINUTOS_QUE_APARTA_EL_COBRO))
            ->where(fn ($q) => $q->where('s.status', 'draft')->orWhere(fn ($q) => $q->where('s.channel', 'pos')
                ->where('s.status', 'pending')))
            ->orderBy('payments.id')
            ->limit(200)
            ->get(['payments.id', 'payments.sale_id', 'payments.payment_intent_id']);

        foreach ($pagos as $pago) {
            $cuenta[$this->resolver((int) $pago->sale_id, (int) $pago->payment_intent_id)]++;
        }

        foreach ($this->qrsDeLaPuertaVencidos() as $pago) {
            $cuenta[$this->resolverEnLaPuerta($pago)]++;
        }

        $cuenta[self::VENCIDO] += $this->cancelarSinCobroVivo(now()->subMinutes(DescuentoDeLaVenta::MINUTOS_QUE_APARTA_EL_COBRO));

        return $cuenta;
    }

    // El datáfono del mostrador rechazado y nunca reenviado: la venta no queda abierta para siempre.
    private function cancelarSinCobroVivo(?\DateTimeInterface $antesDe, ?int $turnoId = null): int
    {
        $ventas = OrdersSales::query()->where('channel', 'pos')->where('status', 'pending')
            ->when($antesDe !== null, fn ($q) => $q->whereNotExists(fn ($r) => $r->from('payments as p')
                ->whereColumn('p.sale_id', 'sales.id')->where('p.updated_at', '>=', $antesDe)->selectRaw('1')))
            ->when($turnoId !== null, fn ($q) => $q->where('cash_register_session_id', $turnoId))
            ->whereExists(fn ($q) => $q->from('payments as p')->whereColumn('p.sale_id', 'sales.id')
                ->where('p.payment_method_id', PagoEnLinea::DATAFONO)->selectRaw('1'))
            ->whereNotExists(fn ($q) => $q->from('payments as p')->whereColumn('p.sale_id', 'sales.id')
                ->where('p.status', 'pending')->selectRaw('1'))
            ->orderBy('id')->limit(200)->get();

        foreach ($ventas as $venta) {
            $this->mostrador->cancelar($venta, null);
        }

        return $ventas->count();
    }

    // El QR de la puerta que nadie pagó ni rechazó: el pedido ya es de la tienda, así que solo vence el QR.
    /** @return list<Payment> */
    private function qrsDeLaPuertaVencidos(): array
    {
        $limite = now()->subMinutes(self::MINUTOS_DE_GRACIA_DEL_QR);

        return Payment::query()
            ->join('sales as s', 's.id', '=', 'payments.sale_id')
            ->join('payment_intents as i', 'i.id', '=', 'payments.payment_intent_id')
            ->where('payments.status', 'pending')
            ->where('payments.payment_method_id', PagoEnLinea::QR)
            ->where('i.provider_reference', 'like', CobroEnLaPuertaConQr::PREFIJO.'%')
            ->where('s.status', 'confirmed')
            ->where('payments.created_at', '<', $limite->copy()->subSeconds(CaducidadDelQr::SEGUNDOS_DE_BOLD))
            ->orderBy('payments.id')
            ->limit(200)
            ->select('payments.*')
            ->get()
            // Bold dice cuándo vence cada QR; la consulta solo descarta lo que seguro sigue en plazo.
            ->filter(fn (Payment $p) => $p->qr_payload === null
                || CaducidadDelQr::desdeElAlta(self::siguientePaso($p), $p->created_at)->lt($limite))
            ->values()->all();
    }

    /** @return array<string, mixed> */
    private static function siguientePaso(Payment $pago): array
    {
        $respuesta = $pago->transaction?->response;

        return is_array($respuesta['next_actions'] ?? null) ? $respuesta['next_actions'] : [];
    }

    // Antes de cerrar se le pregunta a Bold: un pago cuyo aviso no llegó se confirma, no se pierde.
    private function resolverEnLaPuerta(Payment $pago): string
    {
        $intento = PaymentIntent::find($pago->payment_intent_id);
        $consulta = $intento === null ? null : $this->consultar($intento);

        if ($consulta === null) {
            return self::SIN_RESPUESTA;
        }

        return match ($this->confirmacion->aplicar($intento, $consulta, avisarRechazo: false)) {
            ConfirmacionDePago::COBRADO => self::COBRADO,
            ConfirmacionDePago::RECHAZADO => self::VENCIDO,
            // Sigue «en curso» pasado el vencimiento: Bold ya no lo cobrará, el pedido vuelve a efectivo.
            default => $this->puerta->cerrarVencido($pago) ? self::VENCIDO : self::SIN_RESPUESTA,
        };
    }

    // Lo que sigue abierto en un turno de otro día: se resuelve antes de cerrarlo sin arqueo.
    public function resolverTurno(int $turnoId): void
    {
        $abiertas = DB::table('payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.cash_register_session_id', $turnoId)->where('s.status', 'pending')
            ->where('p.status', 'pending')->whereNotNull('p.payment_intent_id')
            ->get(['p.sale_id', 'p.payment_intent_id']);

        foreach ($abiertas as $abierta) {
            $this->resolver((int) $abierta->sale_id, (int) $abierta->payment_intent_id);
        }

        $this->cancelarSinCobroVivo(null, $turnoId);
    }

    // Bold decide: si cobró se captura; si no, el pedido queda escondido como un rechazo (hecho 3).
    private function resolver(int $ventaId, int $intentoId): string
    {
        $intento = PaymentIntent::find($intentoId);

        if ($intento === null) {
            return self::SIN_RESPUESTA;
        }

        $consulta = $this->consultar($intento);

        if ($consulta === null) {
            return self::SIN_RESPUESTA;
        }

        if ($this->confirmacion->aplicar($intento, $consulta) === ConfirmacionDePago::COBRADO) {
            return self::COBRADO;
        }

        $this->vencer($ventaId, $intentoId);

        return self::VENCIDO;
    }

    // El reintento no vuelve a cobrar mientras un cobro cortado pueda haber salido.
    public function antesDeReintentar(PaymentIntent $intento): string
    {
        $consulta = $this->consultar($intento);
        $estado = strtoupper((string) ($consulta['status'] ?? ''));

        // Lo que no es final no se toca: el siguiente reintento vuelve a preguntar.
        if ($estado !== 'APPROVED' && ! in_array($estado, ConfirmacionDePago::FALLIDOS, true)) {
            return self::SIN_RESPUESTA;
        }

        // Quien reintenta está mirando la pantalla: el aviso del «no» le sobra.
        return match ($this->confirmacion->aplicar($intento, (array) $consulta, avisarRechazo: false)) {
            ConfirmacionDePago::COBRADO => self::COBRADO,
            ConfirmacionDePago::RECHAZADO => self::VENCIDO,
            default => self::SIN_RESPUESTA,
        };
    }

    // Desde el panel, sin esperar el barrido: lo que Bold conteste pasa por el proceso del aviso.
    /** @return array{resultado: string, bold: ?string} */
    public function consultarAhora(PaymentIntent $intento): array
    {
        $consulta = $this->consultar($intento);

        if ($consulta === null) {
            return ['resultado' => self::SIN_RESPUESTA, 'bold' => null];
        }

        return [
            'resultado' => $this->confirmacion->aplicar($intento, $consulta),
            'bold' => strtoupper((string) ($consulta['status'] ?? '')),
        ];
    }

    // Null si Bold no contestó; la referencia que Bold no conoce es un cobro que nunca llegó.
    /** @return array<string, mixed>|null */
    private function consultar(PaymentIntent $intento): ?array
    {
        // El datáfono no tiene la consulta del botón de pagos: se mira el aviso guardado en Bold.
        if (CobroDeMostradorConDatafono::esDeMostrador((string) $intento->provider_reference)) {
            return $this->datafonoDelMostrador->consultaDeRespaldo($intento);
        }

        try {
            return $this->bold->checkPayment((string) $intento->provider_reference);
        } catch (FalloDeLaPasarela $e) {
            if ($e->noExiste()) {
                return ['status' => 'EXPIRED'];
            }

            Log::warning('Bold no contestó por un cobro', ['sale_id' => $intento->sale_id, 'codigo' => $e->codigo()]);
        } catch (ConnectionException $e) {
            Log::warning('Bold no contestó por un cobro', ['sale_id' => $intento->sale_id, 'error' => $e->getMessage()]);
        }

        return null;
    }

    // El rechazo ya quedó aplicado; lo que siga en curso o sin capturar se cierra igual.
    private function vencer(int $ventaId, int $intentoId): void
    {
        $venta = OrdersSales::find($ventaId);

        if ($venta === null || in_array($venta->status, ['cancelled', 'completed'], true)) {
            return;
        }

        // El mostrador sí cancela: su venta no la ve el vecino y la caja no cierra con ella abierta.
        if ($venta->channel === 'pos') {
            $this->mostrador->cancelar($venta, null);

            return;
        }

        $pago = Payment::where('payment_intent_id', $intentoId)->where('status', 'pending')->first();

        if ($pago !== null) {
            $this->liberacion->liberar($pago, 'No se completó el pago en línea.');
        }
    }
}
