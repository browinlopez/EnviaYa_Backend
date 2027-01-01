<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DatafonoPorEscoger;
use App\Exceptions\FalloDeLaPasarela;
use App\Exceptions\SinDatafono;
use App\Models\Order\OrdersSales;
use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// El datáfono en el mostrador: la venta `pos` espera abierta, como la del QR, hasta que Bold avisa.
class CobroDeMostradorConDatafono
{
    public const PREFIJO = 'MDT-';

    public const LO_LLEVA_UN_DOMICILIARIO = 'Ese datáfono lo lleva un domiciliario. Devuélvelo al mostrador para cobrar aquí.';

    // Los mismos topes de la consulta de respaldo que el datáfono de los pedidos.
    private const ESPERA_PARA_CONSULTAR = 20;

    private const VENTANA_DE_CONSULTA = 15;

    public function __construct(
        private readonly BoldDatafono $bold,
        private readonly CobroConDatafono $datafono,
    ) {}

    public static function esDeMostrador(?string $referencia): bool
    {
        return $referencia !== null && str_starts_with($referencia, self::PREFIJO);
    }

    // El que lleva un domiciliario no está en la tienda: el Mostrador no cobra con él hasta que vuelva.
    /** @return Collection<int, BoldTerminal> */
    public function datafonos(int $negocio): Collection
    {
        return BoldTerminal::where('business_id', $negocio)->enElMostrador()->orderBy('id')->get();
    }

    public function escoger(int $negocio, ?int $datafonoId): BoldTerminal
    {
        $lista = $this->datafonos($negocio);

        if ($datafonoId !== null) {
            return $lista->firstWhere('id', $datafonoId) ?? throw new RuntimeException(
                BoldTerminal::where('business_id', $negocio)->whereKey($datafonoId)->exists()
                    ? self::LO_LLEVA_UN_DOMICILIARIO : 'Ese datáfono no es de tu tienda.');
        }

        // El que se queda en el Mostrador cobra sin preguntar; sin él, como antes.
        $delMostrador = $lista->firstWhere('en_mostrador', true);
        if ($delMostrador !== null) {
            return $delMostrador;
        }

        return match ($lista->count()) {
            0 => throw new SinDatafono(BoldTerminal::where('business_id', $negocio)->exists()
                ? self::LO_LLEVA_UN_DOMICILIARIO : 'Agrega tu datáfono en Domiciliarios → Datáfonos de la tienda.'),
            1 => $lista->first(),
            default => throw new DatafonoPorEscoger('Escoge con qué datáfono cobrar.'),
        };
    }

    // Reenviar lo mismo que ya está en el datáfono no manda otro: Bold no deja retirar el primero.
    public function cobrar(OrdersSales $venta, BoldTerminal $datafono, string $medio): Payment
    {
        // Bold cobra pesos enteros y la captura compara exacto: un total con centavos no se cobra.
        if (round((float) $venta->total) !== round((float) $venta->total, 2)) {
            throw new RuntimeException('El total tiene centavos y no se puede cobrar con el datáfono.');
        }

        [$pago, $nuevo] = DB::transaction(fn () => $this->preparar($venta, $datafono, $medio));

        if (! $nuevo) {
            return $pago;
        }

        $intento = PaymentIntent::findOrFail($pago->payment_intent_id);

        try {
            $integracion = $this->bold->cobrar($datafono->model, $datafono->serial, (string) $intento->provider_reference,
                (int) round((float) $venta->total), "Venta de mostrador #{$venta->id}", $medio);
        } catch (\Throwable $e) {
            // Bold no lo recibió: queda como rechazado y la tienda reenvía o cancela.
            $this->marcarFallido($intento);

            throw $e;
        }

        $intento->forceFill(['status' => 'active', 'response' => ['integration_id' => $integracion]])->save();

        return $pago->fresh() ?? $pago;
    }

    // Para cuando el aviso de Bold no llega o tarda: la pantalla del mostrador consulta.
    public function consultar(OrdersSales $venta): void
    {
        $pago = $this->cobroVivo($venta);
        $intento = $pago === null ? null : PaymentIntent::find($pago->payment_intent_id);
        $yaEspero = $pago?->created_at !== null && $pago->created_at->lt(now()->subSeconds(self::ESPERA_PARA_CONSULTAR));

        if ($intento === null || ! $yaEspero || ! Cache::add('datafono:consulta:'.$intento->id, true, self::VENTANA_DE_CONSULTA)) {
            return;
        }

        try {
            $final = $this->avisoFinal((string) $intento->provider_reference);
            if ($final !== null) {
                $this->aplicarAviso($intento, $final);
            }
        } catch (FalloDeLaPasarela $e) {
            Log::warning('Bold no pudo informar del datáfono del mostrador', ['venta' => $venta->id, 'codigo' => $e->codigo()]);
        }
    }

    // Lo que diga Bold de un cobro viejo; sin aviso final pasado el plazo, el datáfono ya lo soltó.
    /** @return array<string, mixed>|null */
    public function consultaDeRespaldo(PaymentIntent $intento): ?array
    {
        try {
            $final = $this->avisoFinal((string) $intento->provider_reference);
        } catch (FalloDeLaPasarela $e) {
            Log::warning('Bold no contestó por un datáfono del mostrador', ['sale_id' => $intento->sale_id, 'codigo' => $e->codigo()]);

            return null;
        }

        return $final === null ? ['status' => 'EXPIRED'] : CobroConDatafono::consultaDesdeAviso($final);
    }

    // Se reenvió y el cliente igual pagó el primero: mientras la venta espere, ese pago vale.
    /** @param array<string, mixed> $aviso */
    public function aplicarAviso(PaymentIntent $intento, array $aviso): string
    {
        $consulta = CobroConDatafono::consultaDesdeAviso($aviso);

        if (($consulta['status'] ?? null) === 'APPROVED') {
            $intento = DB::transaction(fn () => $this->rescatar($intento, $consulta)) ?? $intento;
        }

        return $this->datafono->aplicarAviso($intento, $aviso);
    }

    /** @return array{datafono: array{id: int, name: string}|null, medio: string|null} */
    public static function delPago(?Payment $pago): array
    {
        $intento = $pago?->payment_intent_id === null ? null : PaymentIntent::find($pago->payment_intent_id);
        $payload = (array) ($intento->payload ?? []);
        $datafono = is_array($payload['datafono'] ?? null) ? $payload['datafono'] : null;

        return [
            'datafono' => $datafono === null ? null : ['id' => (int) ($datafono['id'] ?? 0), 'name' => (string) ($datafono['name'] ?? '')],
            'medio' => in_array($payload['medio'] ?? null, ['qr', 'tarjeta'], true) ? $payload['medio'] : null,
        ];
    }

    /** @return array{0: Payment, 1: bool} el pago y si hay que mandarlo a Bold */
    private function preparar(OrdersSales $venta, BoldTerminal $datafono, string $medio): array
    {
        $fresca = OrdersSales::whereKey($venta->id)->lockForUpdate()->first();

        if ($fresca === null || $fresca->channel !== 'pos' || $fresca->status !== 'pending') {
            throw new RuntimeException('Esta venta ya no está esperando el pago.');
        }

        $vivo = $this->cobroVivo($fresca);
        if ($vivo !== null) {
            $antes = self::delPago($vivo);
            if ($antes['medio'] === $medio && $antes['datafono']['id'] === (int) $datafono->id) {
                return [$vivo, false];
            }

            // Con otro medio o en otro datáfono: el de antes se suelta y, si igual lo pagan, se rescata.
            $this->soltar($fresca);
        }

        // Bold pide una referencia única por cobro: el primero es MDT-{venta}, un reenvío lleva su número.
        $enviados = PaymentIntent::where('sale_id', $fresca->id)->where('provider_reference', 'like', self::PREFIJO.'%')->count();
        $referencia = self::PREFIJO.$fresca->id.($enviados > 0 ? '-'.($enviados + 1) : '');

        $intento = PaymentIntent::create([
            'sale_id' => $fresca->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'provider_reference' => $referencia,
            'amount' => $fresca->total,
            'currency' => $fresca->currency ?? 'COP',
            'status' => 'pending',
            'payload' => ['reference' => $referencia, 'datafono' => $datafono->forma(), 'medio' => $medio],
        ]);

        PaymentTransaction::create([
            'payment_intent_id' => $intento->id,
            'sale_id' => $fresca->id,
            'currency' => $intento->currency,
            'method' => 'DATAFONO',
            'status' => 'pending',
            'amount' => $fresca->total,
        ]);

        $pago = Payment::create([
            'sale_id' => $fresca->id,
            'business_id' => $fresca->business_id,
            'payment_method_id' => PagoEnLinea::DATAFONO,
            'payment_intent_id' => $intento->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'amount' => $fresca->total,
            'currency' => $intento->currency,
            'status' => 'pending',
            'idempotency_key' => 'mostrador-datafono:'.$fresca->id.':'.$intento->id,
        ]);

        return [$pago, true];
    }

    // Un pago cerrado no se reabre (la base lo impide): el rescate va en un intento nuevo.
    /** @param array<string, mixed> $consulta */
    private function rescatar(PaymentIntent $intento, array $consulta): ?PaymentIntent
    {
        $pago = Payment::where('payment_intent_id', $intento->id)->lockForUpdate()->first();
        $venta = $pago === null ? null : OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->first();
        $monto = $consulta['amount']['total_amount'] ?? null;

        if ($pago?->status !== 'cancelled' || $venta?->channel !== 'pos' || $venta->status !== 'pending'
            || ! is_numeric($monto) || round((float) $monto, 2) !== round((float) $pago->amount, 2)) {
            return null;
        }

        $this->soltar($venta);
        $nuevo = PaymentIntent::create([
            'sale_id' => $venta->id, 'provider' => PagoEnLinea::PROVEEDOR, 'provider_reference' => $intento->provider_reference.'-tarde',
            'amount' => $pago->amount, 'currency' => $pago->currency, 'status' => 'active',
            'payload' => [...(array) $intento->payload, 'rescatado_de' => $intento->id],
        ]);
        PaymentTransaction::create([
            'payment_intent_id' => $nuevo->id, 'sale_id' => $venta->id, 'currency' => $nuevo->currency,
            'method' => 'DATAFONO', 'status' => 'pending', 'amount' => $pago->amount,
        ]);
        Payment::create([
            'sale_id' => $venta->id, 'business_id' => $venta->business_id, 'payment_method_id' => PagoEnLinea::DATAFONO,
            'payment_intent_id' => $nuevo->id, 'provider' => PagoEnLinea::PROVEEDOR, 'amount' => $pago->amount,
            'currency' => $pago->currency, 'status' => 'pending', 'idempotency_key' => 'mostrador-datafono:'.$venta->id.':'.$nuevo->id,
        ]);

        return $nuevo;
    }

    // Lo del datáfono que sigue esperando se cancela; la venta sigue abierta.
    private function soltar(OrdersSales $venta): void
    {
        $intentos = PaymentIntent::where('sale_id', $venta->id)->where('provider_reference', 'like', self::PREFIJO.'%')->pluck('id');

        DB::table('payments')->whereIn('payment_intent_id', $intentos)->where('status', 'pending')->update(['status' => 'cancelled']);
        DB::table('payment_transactions')->whereIn('payment_intent_id', $intentos)->where('status', 'pending')
            ->update(['status' => 'cancelled']);
        DB::table('payment_intents')->whereIn('id', $intentos)->whereIn('status', ['pending', 'active'])->update(['status' => 'cancelled']);
    }

    private function marcarFallido(PaymentIntent $intento): void
    {
        DB::transaction(function () use ($intento) {
            DB::table('payments')->where('payment_intent_id', $intento->id)->where('status', 'pending')->update(['status' => 'failed']);
            DB::table('payment_transactions')->where('payment_intent_id', $intento->id)->where('status', 'pending')
                ->update(['status' => 'failed']);
            DB::table('payment_intents')->where('id', $intento->id)->whereIn('status', ['pending', 'active'])->update(['status' => 'failed']);
        });
    }

    /** @return array<string, mixed>|null */
    private function avisoFinal(string $referencia): ?array
    {
        return collect($this->bold->consultar($referencia))
            ->first(fn (array $a) => in_array($a['type'] ?? null, ['SALE_APPROVED', 'SALE_REJECTED'], true));
    }

    private function cobroVivo(OrdersSales $venta): ?Payment
    {
        return Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', PagoEnLinea::DATAFONO)->whereNotNull('payment_intent_id')->orderByDesc('id')->first();
    }
}
