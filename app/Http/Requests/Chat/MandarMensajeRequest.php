<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Un mensaje del chat, que puede ser texto o una tarjeta de pedido.
 */
class MandarMensajeRequest extends FormRequest
{
    /** Las tarjetas que existen de verdad. */
    private const TARJETAS = ['preorder', 'preorder_status', 'cupon_regalo'];

    /** Lo que cabe en un mensaje escrito. */
    private const TOPE_TEXTO = 1000;

    /** Lo que cabe en una tarjeta: la columna es TEXT y le caben 64 KB. */
    private const TOPE_TARJETA = 30000;

    /*
     * La ruta ya exige sesion. Y escribir EN NOMBRE DE OTRO lo impide el
     * controlador comparando `user_id` con la sesion, que es donde tiene que
     * estar: aqui solo se mira la forma de lo que llega.
     */
    public function authorize(): bool
    {
        return true;
    }

    // La app no manda user_id (lo quita sinIdentidadPropia): lo tomamos del token.
    protected function prepareForValidation(): void
    {
        if (! $this->filled('user_id') && $this->user()) {
            $this->merge(['user_id' => $this->user()->user_id]);
        }
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|exists:users,id',
            'recipient_id' => 'required|exists:users,id',
            'content' => 'required|string|max:'.$this->tope(),

            /*
             * OPCIONAL, y eso es lo que deja intacta a la app publicada.
             *
             * Quien no lo manda --la app de hoy-- sigue igual que siempre:
             * el servidor deduce el negocio cuando no hay duda y lo deja
             * nulo cuando la hay. Quien si lo manda --el panel, que sabe
             * que local esta mirando-- consigue que dos locales del mismo
             * dueno tengan dos conversaciones separadas.
             */
            'busines_id' => 'sometimes|nullable|integer|exists:businesses,id',

            // La pone la app, una por mensaje: con la misma no se guarda dos veces.
            'client_key' => 'sometimes|nullable|uuid',
            'reply_to_message_id' => 'sometimes|nullable|integer|min:1',
        ];
    }

    /**
     * Mil caracteres para un mensaje, treinta mil para una tarjeta.
     *
     * UN MENSAJE ESCRITO NO PASA DE MIL LETRAS; una TARJETA —el pedido
     * armado, que viaja como JSON con nombres, precios y fotos de cada
     * producto— pasaba de mil con cuatro productos y el envio se rechazaba.
     *
     * Y SOLO LAS TARJETAS QUE EXISTEN: con cualquier `type` bastaba envolver
     * un texto en JSON para saltarse el tope de mil. Por eso se comprueba
     * contra la lista y no contra «parece JSON».
     *
     * Esto vive en el FormRequest y no en el controlador porque es
     * exactamente su trabajo: decidir que entrada se acepta. El controlador
     * se queda con lo suyo, que es a quien se le manda.
     */
    private function tope(): int
    {
        $contenido = $this->input('content');

        if (! is_string($contenido)) {
            return self::TOPE_TEXTO;
        }

        $tarjeta = json_decode($contenido, true);

        return is_array($tarjeta) && in_array($tarjeta['type'] ?? null, self::TARJETAS, true)
            ? self::TOPE_TARJETA
            : self::TOPE_TEXTO;
    }
}
