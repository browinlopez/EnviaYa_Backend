<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AnotarPagoRequest;
use App\Http\Requests\Conjunto\CuentaDeRecaudoRequest;
use App\Http\Requests\Conjunto\MotivoDelPagoRequest;
use App\Http\Requests\Conjunto\PagosDelConjuntoRequest;
use App\Models\Conjunto\ComplexPayment;
use App\Services\Conjuntos\RecaudoDelConjunto;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// Los pagos que reciben en el conjunto. Solo la administración: en portería no sale nada de esto.
class RecaudoController extends Controller
{
    public function __construct(private readonly RecaudoDelConjunto $recaudo) {}

    public function index(PagosDelConjuntoRequest $request): JsonResponse
    {
        return response()->json($this->recaudo->lista($this->conjunto($request), $request->validated()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $pago = $this->recaudo->uno($this->conjunto($request), $id);

        return $pago === null ? $this->noEsta() : response()->json(['data' => $pago]);
    }

    public function anotar(AnotarPagoRequest $request): JsonResponse
    {
        try {
            $pago = $this->recaudo->anotar($this->conjunto($request), $this->quien($request), $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => "Pago anotado. Recibo {$pago->recibo()}.", 'id' => $pago->id], 201);
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        return $this->decidir(fn () => $this->recaudo->confirmar($this->conjunto($request), $id, $this->quien($request)),
            fn (ComplexPayment $p) => "Pago confirmado. Recibo {$p->recibo()}.");
    }

    public function rechazar(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->decidir(fn () => $this->recaudo->rechazar($this->conjunto($request), $id, $this->quien($request), (string) $request->validated('motivo')),
            fn () => 'Pago rechazado. El vecino ve el motivo y puede enviarlo otra vez.');
    }

    public function anular(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->decidir(fn () => $this->recaudo->anular($this->conjunto($request), $id, $this->quien($request), (string) $request->validated('motivo')),
            fn (ComplexPayment $p) => "Pago anulado. El recibo {$p->recibo()} ya no vale.");
    }

    public function ajustes(CuentaDeRecaudoRequest $request): JsonResponse
    {
        $ajustes = $this->recaudo->guardarAjustes($this->conjunto($request), $this->quien($request), $request->validated());

        return response()->json(['message' => 'Guardado. Así lo ven los vecinos en la app.', 'data' => $ajustes->ficha()]);
    }

    public function comprobantes(PagosDelConjuntoRequest $request): BinaryFileResponse|JsonResponse
    {
        $mes = (string) ($request->validated('mes') ?? now((string) config('app.timezone'))->format('Y-m'));
        try {
            $zip = $this->recaudo->comprobantesDelMes($this->conjunto($request), $mes);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $zip === null
            ? response()->json(['message' => 'Ese mes no tiene comprobantes guardados.'], 404)
            : response()->download($zip, "comprobantes-{$mes}.zip")->deleteFileAfterSend();
    }

    // Sin sesión: la llave es la firma del enlace, que caduca y ampara un solo recibo.
    public function recibo(int $id): Response
    {
        $pdf = $this->recaudo->reciboEnPdf($id);
        abort_if($pdf === null, 404, 'Ese recibo ya no vale.');

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"recibo-{$id}.pdf\"", 'Cache-Control' => 'private, no-store']);
    }

    /**
     * @param  Closure(): ?ComplexPayment  $hacer
     * @param  Closure(ComplexPayment): string  $mensaje
     */
    private function decidir(Closure $hacer, Closure $mensaje): JsonResponse
    {
        try {
            $pago = $hacer();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $pago === null ? $this->noEsta() : response()->json(['message' => $mensaje($pago)]);
    }

    private function noEsta(): JsonResponse
    {
        return response()->json(['message' => 'Ese pago no es de tu conjunto.'], 404);
    }

    private function quien(Request $request): int
    {
        return (int) $request->user()->getKey();
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
