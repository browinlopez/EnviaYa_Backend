<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Exceptions\FalloDeLaPasarela;
use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Models\Order\OrdersSales;
use App\Models\Payment\PaymentIntent;
use App\Services\BoldService;
use App\Services\ConfirmacionDePago;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

// El sondeo de la pantalla de pago: pregunta a Bold y cierra igual que el aviso (ADR-006 §2).
class PaymentController extends Controller
{
    use ComprobarPertenencia;

    public function __construct(private readonly ConfirmacionDePago $confirmacion) {}

    // La app manda el número del pedido como `referenceId`; se consulta con el intento más reciente.
    public function checkStatusByReference(Request $request, BoldService $bold): JsonResponse
    {
        $referencia = (string) $request->query('referenceId', '');

        if ($referencia === '') {
            return response()->json(['message' => 'referenceId es requerido'], 422);
        }

        $intento = ctype_digit($referencia)
            ? PaymentIntent::where('sale_id', (int) $referencia)->orderByDesc('id')->first()
            : PaymentIntent::where('provider', 'bold')->where('provider_reference', $referencia)->first();

        if ($intento === null || ! $this->puedeVer($request, $intento)) {
            return response()->json(['message' => 'No hay intento de pago para esa orden'], 404);
        }

        $respuesta = $this->consultar($intento, $bold);
        $datos = $respuesta->getData(true);

        if ($respuesta->getStatusCode() === 200) {
            $datos['status'] = self::paraLaApp((string) ($datos['payment_status'] ?? ''));
        }

        return response()->json($datos, $respuesta->getStatusCode());
    }

    // La app instalada da por rechazado lo que no sea APPROVED, RUNNING o ACTIVE; PROCESSING es espera.
    public static function paraLaApp(string $estado): string
    {
        $estado = strtoupper($estado);

        return $estado === 'APPROVED' || in_array($estado, ConfirmacionDePago::FALLIDOS, true) ? $estado : 'RUNNING';
    }

    public function checkStatus(Request $request, string $ref, BoldService $bold): JsonResponse
    {
        $intento = PaymentIntent::where('provider', 'bold')->where('provider_reference', $ref)->first();

        if ($intento === null || ! $this->puedeVer($request, $intento)) {
            return response()->json(['message' => 'No encontramos ese pago.'], 404);
        }

        return $this->consultar($intento, $bold);
    }

    private function consultar(PaymentIntent $intento, BoldService $bold): JsonResponse
    {
        try {
            $datos = $bold->checkPayment($intento->provider_reference);
        } catch (FalloDeLaPasarela $e) {
            // El cuerpo de la pasarela va al registro, no a la pantalla de quien compró.
            Log::warning('Bold no pudo informar del pago', [
                'referencia' => $intento->provider_reference,
                'estado_de_la_pasarela' => $e->estado(),
                'codigo' => $e->codigo(),
                'respuesta' => $e->getMessage(),
            ]);

            return $e->noExiste()
                ? response()->json(['message' => 'No encontramos ese pago.'], 404)
                : response()->json(['message' => 'No pudimos consultar el pago en este momento. Intenta de nuevo en un momento.'], 500);
        }

        $this->confirmacion->aplicar($intento, $datos);
        $venta = OrdersSales::find($intento->sale_id);

        return response()->json([
            'payment_status' => strtoupper((string) ($datos['status'] ?? '')),
            'order_payment_state' => $venta?->payment_state,
            'data' => $datos,
        ]);
    }

    // Solo el comprador del pedido, su tienda o el equipo: la referencia sola no da acceso.
    private function puedeVer(Request $request, PaymentIntent $intento): bool
    {
        $venta = OrdersSales::with('buyer')->find($intento->sale_id);
        $usuario = $request->user();

        if ($venta === null || $usuario === null) {
            return false;
        }

        return (int) $venta->buyer?->user_id === (int) $usuario->getKey()
            || $this->administraElNegocio($request, $venta->business_id);
    }
}
