<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Una venta en el mostrador: sus líneas y cómo se pagó.
 *
 * Validaba en línea dentro del controlador; el acuerdo del proyecto es que
 * cada endpoint nuevo estrene su FormRequest (ver
 * `scripts/validaciones_en_linea.py`). Las reglas son las mismas.
 */
class RegistrarVentaDeMostradorRequest extends FormRequest
{
    /** La puerta la cuida la ruta (sesión y pertenencia al negocio). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lineas' => 'required|array|min:1|max:100',
            'lineas.*.products_id' => 'required|integer',
            'lineas.*.amount' => 'nullable|integer|min:1|max:1000',
            'lineas.*.pedido_por' => 'nullable|in:valor,cantidad',
            'lineas.*.requested_value' => 'nullable|numeric|min:100|max:1000000',
            'lineas.*.requested_qty' => 'nullable|numeric|min:0.001|max:5000',
            /*
             * EL PRECIO QUE SE CAMBIÓ EN EL MOSTRADOR. En persona el dueño
             * rebaja o redondea --«a usted se lo dejo en $3.000»--: es su
             * venta, en su negocio. Sin él, manda el precio del producto.
             */
            // Mínimo $100: por debajo de $50 el redondeo al 100 lo dejaba en $0.
            'lineas.*.price' => 'nullable|numeric|min:100|max:100000000',
            // `qr`: Bre-B por Bold. La transferencia ya no se anota; las viejas se siguen leyendo.
            'forma_de_pago' => 'nullable|in:efectivo,qr,datafono,fiado',
            // Decisión del dueño (2026-12-29): fiar en el Mostrador a un cliente con cupo.
            'cliente_id' => 'required_if:forma_de_pago,fiado|nullable|integer|min:1',
            // Con datáfono: cuál, si la tienda tiene varios, y QR (lo de siempre) o tarjeta.
            'datafono_id' => 'nullable|integer|min:1',
            'medio' => 'nullable|in:qr,tarjeta',
            'cash_tendered' => 'nullable|numeric|min:0|max:10000000',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lineas.*.price.min' => 'El precio por unidad debe ser de al menos $100.',
            'forma_de_pago.in' => 'En el mostrador se cobra en efectivo, con QR, con el datáfono o fiado.',
            'cliente_id.required_if' => 'Escoge a quién le fías.',
            'medio.in' => 'Con el datáfono se cobra con QR o con tarjeta.',
        ];
    }
}
