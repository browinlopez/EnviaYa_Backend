<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Exceptions\FalloDeLaPasarela;
use App\Http\Controllers\Controller;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentEvent;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Services\BoldService;
use App\Services\CobroConDatafono;
use App\Services\CobroDeMostradorConDatafono;
use App\Services\ConfirmacionDePago;
use App\Services\DevolucionDelPedido;
use App\Services\PagoEnLinea;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-006 §2: el aviso se guarda si la firma vale; lo que cobra es la consulta a Bold, no el aviso.
class BoldWebhookController extends Controller
{
    // https://developers.bold.co/webhook: VOID_REJECTED no va aquí, la venta sigue aprobada.
    private const DE_ANULACION = ['VOID_APPROVED'];

    public function __construct(
        private readonly BoldService $bold,
        private readonly ConfirmacionDePago $confirmacion,
        private readonly DevolucionDelPedido $devoluciones,
        private readonly CobroConDatafono $datafono,
        private readonly CobroDeMostradorConDatafono $mostrador,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $crudo = $request->getContent();

        if (! $this->firmaValida($request, $crudo)) {
            Log::warning('Bold webhook: firma inválida', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Firma inválida'], 400);
        }

        $aviso = json_decode($crudo, true);

        if (! is_array($aviso)) {
            return response()->json(['message' => 'Payload inválido'], 400);
        }

        $evento = $this->guardar($aviso, $crudo);

        // Repetido y ya procesado: no cobra dos veces. Si quedó a medias (Bold no contestó), se retoma.
        if ($evento->processed_at !== null) {
            return response()->json(['ok' => true, 'duplicated' => true]);
        }

        $intento = $this->intento($aviso);

        if ($intento === null) {
            $this->cerrar($evento, 'No hay intento de pago con esa referencia.');

            // Ya quedó anotado: un 200 para que Bold no reintente algo que no se puede casar.
            return response()->json(['ok' => true, 'matched' => false]);
        }

        $evento->forceFill(['payment_intent_id' => $intento->id])->save();

        if (CobroConDatafono::esDelDatafono((string) $intento->provider_reference)) {
            return $this->delDatafono($evento, $intento, $aviso);
        }

        try {
            $consulta = $this->bold->checkPayment($intento->provider_reference);
        } catch (FalloDeLaPasarela $e) {
            $evento->forceFill(['processing_error' => 'Bold no contestó la consulta ('.$e->estado().').'])->save();

            // Sin la consulta no se cobra; un 503 hace que Bold vuelva a avisar.
            return response()->json(['message' => 'No pudimos confirmar el pago con Bold.'], 503);
        }

        $tipo = (string) ($aviso['type'] ?? '');
        $real = strtoupper((string) ($consulta['status'] ?? ''));

        $resultado = in_array($tipo, self::DE_ANULACION, true)
            ? $this->devoluciones->confirmarAnulacion($intento, $real)
            : $this->confirmacion->aplicar($intento, $consulta);

        $this->cerrar($evento, $tipo === 'SALE_APPROVED' && $real !== 'APPROVED'
            ? "El aviso dice aprobado y Bold dice {$real}: no se cobra."
            : ($resultado === ConfirmacionDePago::SIN_COBRO ? ConfirmacionDePago::MARCA_SIN_CAPTURAR : null));

        return response()->json(['ok' => true, 'resultado' => $resultado]);
    }

    // El datáfono no tiene consulta de estado: manda el aviso firmado con nuestra llave del datáfono.
    /** @param array<string, mixed> $aviso */
    private function delDatafono(PaymentEvent $evento, PaymentIntent $intento, array $aviso): JsonResponse
    {
        $tipo = (string) ($aviso['type'] ?? '');
        $idBold = $aviso['data']['payment_id'] ?? null;

        // El mismo cobro de Bold con otro `id` de aviso: ya quedó cobrado y no se vuelve a aplicar.
        $repetido = is_scalar($idBold) && (string) $idBold !== '' && Payment::where('provider', PagoEnLinea::PROVEEDOR)
            ->where('provider_payment_id', (string) $idBold)->where('status', 'succeeded')->exists();

        $resultado = match (true) {
            $repetido => ConfirmacionDePago::COBRADO,
            in_array($tipo, self::DE_ANULACION, true) => $this->devoluciones->confirmarAnulacion($intento, 'VOIDED'),
            CobroDeMostradorConDatafono::esDeMostrador((string) $intento->provider_reference) => $this->mostrador->aplicarAviso($intento, $aviso),
            default => $this->datafono->aplicarAviso($intento, $aviso),
        };

        $this->cerrar($evento, $resultado === ConfirmacionDePago::SIN_COBRO ? ConfirmacionDePago::MARCA_SIN_CAPTURAR : null);

        return response()->json(['ok' => true, 'resultado' => $resultado] + ($repetido ? ['duplicated' => true] : []));
    }

    /** @param array<string, mixed> $aviso */
    private function guardar(array $aviso, string $crudo): PaymentEvent
    {
        // Sin `id` de Bold, dos avisos con el mismo cuerpo son el mismo aviso.
        $llave = (string) ($aviso['id'] ?? '') ?: 'sha256:'.hash('sha256', $crudo);
        $existente = PaymentEvent::where('provider', 'bold')->where('notification_id', $llave)->first();

        if ($existente !== null) {
            return $existente;
        }

        try {
            // En un punto de guardado: en PostgreSQL el choque del único deja inservible la transacción.
            return DB::transaction(fn () => PaymentEvent::create([
                'provider' => 'bold',
                'notification_id' => mb_substr($llave, 0, 120),
                'event_type' => mb_substr((string) ($aviso['type'] ?? 'unknown'), 0, 50),
                'reference_id' => mb_substr((string) ($this->referencia($aviso) ?? $this->transaccion($aviso) ?? 'unknown'), 0, 255),
                'payload' => $aviso,
                'received_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return PaymentEvent::where('provider', 'bold')->where('notification_id', $llave)->firstOrFail();
        }
    }

    /** @param array<string, mixed> $aviso */
    private function intento(array $aviso): ?PaymentIntent
    {
        $referencia = $this->referencia($aviso);

        if ($referencia !== null) {
            $intento = PaymentIntent::where('provider', 'bold')->where('provider_reference', $referencia)->first();

            if ($intento !== null) {
                return $intento;
            }
        }

        $transaccion = $this->transaccion($aviso);
        $id = $transaccion === null ? null
            : PaymentTransaction::where('provider_transaction_id', $transaccion)->value('payment_intent_id');

        return $id === null ? null : PaymentIntent::find($id);
    }

    /** @param array<string, mixed> $aviso */
    private function referencia(array $aviso): ?string
    {
        $referencia = $aviso['data']['metadata']['reference'] ?? null;

        return is_string($referencia) && $referencia !== '' ? $referencia : null;
    }

    /** @param array<string, mixed> $aviso */
    private function transaccion(array $aviso): ?string
    {
        $id = $aviso['subject'] ?? ($aviso['data']['payment_id'] ?? null);

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    private function cerrar(PaymentEvent $evento, ?string $error): void
    {
        $evento->forceFill(['processed_at' => now(), 'processing_error' => $error])->save();
    }

    private function firmaValida(Request $request, string $crudo): bool
    {
        $firma = (string) $request->header('x-bold-signature', '');

        if ($firma === '') {
            return false;
        }

        $secreto = (string) config('services.bold.webhook_secret', '');
        $modoPruebas = (bool) config('services.bold.modo_pruebas', false)
            && config('services.bold.entorno') !== 'produccion';
        // developers.bold.co/webhook: el datáfono firma con su llave; lo demás, con la del Botón.
        $llaves = array_values(array_filter([
            (string) config('services.bold.boton_secret_key', ''),
            $secreto,
            (string) config('services.bold.datafono_key', ''),
        ], fn ($l) => $l !== ''));

        // Un HMAC con llave vacía lo calcula cualquiera: sin llave solo pasa el sandbox declarado.
        if ($llaves === [] && ! $modoPruebas) {
            Log::error('Bold webhook: falta la llave secreta de Bold y no hay modo pruebas; se rechaza');

            return false;
        }

        $cuerpo = base64_encode($crudo);

        if ($modoPruebas) {
            // Bold sandbox firma con llave vacía (https://developers.bold.co/webhook); que quede a la vista.
            Log::warning('Bold webhook: BOLD_MODO_PRUEBAS activo, se admite la firma con llave vacía');
            $llaves = array_unique(['', ...$llaves]);
        }

        foreach ($llaves as $llave) {
            if (hash_equals(hash_hmac('sha256', $cuerpo, $llave), $firma)) {
                return true;
            }
        }

        return false;
    }
}
