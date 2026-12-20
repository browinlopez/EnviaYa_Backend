<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Models\Payment\PaymentForms;
use App\Models\Payment\PaymentMethods;
use App\Services\MediosDePago;
use App\Services\PagoEnLinea;
use Illuminate\Http\Request;

class MediosDePagoController extends Controller
{
    use ComprobarPertenencia;

    // Obtener métodos de pago
    /**
     * Solo los medios que el sistema SABE COBRAR.
     *
     * La tabla tiene seis y solo tres se cobran: efectivo en la puerta, y
     * tarjeta de credito y QR por pasarela. Los otros tres —tarjeta debito,
     * transferencia bancaria y pago movil— se ofrecian igual, y elegir uno
     * dejaba el pedido en `pending_cash`: nadie abria un cobro, el comprador
     * creia que habia transferido, y el domiciliario llegaba esperando
     * efectivo. Nadie habia acordado nada.
     *
     * Se filtra POR CODIGO y no apagandolos en la tabla: si manana alguien
     * vuelve a encender la fila desde el panel, el hueco no reaparece. La
     * lista de lo que se cobra vive en un solo sitio, `PagoEnLinea`, que es la
     * misma que decide si se abre el cobro.
     */
    public function paymentMethods(Request $request)
    {
        // «Solo cuentas de prueba» se le muestra encendido a esas cuentas y a nadie más.
        $visibles = array_intersect(MediosDePago::para($request->user()?->getKey()), PagoEnLinea::metodosQueSeCobran());
        $methods = PaymentMethods::with('forms')
            ->whereIn('id', $visibles)
            ->orderBy('id')
            ->get();

        // La forma de antes, con el `pivot` en los nombres de MySQL (sin `code`, que es nuevo).
        return response()->json($methods->map(fn (PaymentMethods $m) => [
            'methods_id' => (int) $m->id,
            'name' => $m->name,
            'state' => 1,
            'forms' => $m->forms->sortBy('id')->values()->map(fn (PaymentForms $f) => [
                'forms_id' => (int) $f->id,
                'name' => $f->name,
                'state' => (int) $f->status,
                'pivot' => ['methods_id' => (int) $m->id, 'forms_id' => (int) $f->id],
            ]),
        ]));
    }
}
