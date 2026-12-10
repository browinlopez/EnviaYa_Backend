<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Landing\SolicitudDesdeLaWebRequest;
use App\Jobs\AvisarDeSolicitudDeLaWeb;
use App\Models\Operacion\LandingRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * LO QUE MANDAN LOS FORMULARIOS DE LA WEB PÚBLICA
 *
 * Seis formularios de la landing entran por acá: contacto, alta de comercio,
 * alta de domiciliario, alta de conjunto, "suma tu barrio" y eliminación de
 * cuenta. Hasta ahora ninguno guardaba nada —la web validaba, decía "¡Listo!"
 * y descartaba el mensaje—, así que cada tendero que pidió entrar se perdió.
 *
 * ES PÚBLICO Y NO PUEDE EXIGIR TOKEN
 *
 * Quien escribe todavía no tiene cuenta: ese es justamente el punto. Las
 * defensas son otras y están puestas en capas:
 *
 *  · Límite por IP en la ruta. Una persona envía una vez; seis por minuto
 *    deja margen para reintentar y corta el envío automático.
 *  · Trampa (honeypot). La web ya la filtra en el navegador, pero un script
 *    que llame directo a la API no pasa por ahí. Si viene rellena se responde
 *    que sí y no se guarda nada: un bot que recibe un error aprende a
 *    esquivar la trampa; uno que recibe éxito, no.
 *  · Autorización obligatoria. Sin el consentimiento marcado no se guarda,
 *    porque la Ley 1581 de 2012 no admite consentimiento tácito.
 *
 * AVISA AL EQUIPO, Y NO LE RESPONDE A QUIEN ESCRIBE
 *
 * `AvisarDeSolicitudDeLaWeb` manda un correo a `ALERTAS_CORREO` por cada
 * solicitud que entra. Va en la cola y no acá: quien manda el formulario está
 * esperando su radicado en pantalla, y el envío no puede cobrárselo a esa
 * persona ni tumbar una solicitud que ya está guardada.
 *
 * Antes no avisaba a nadie, y la bandeja del panel sólo funciona si alguien se
 * acuerda de abrirla. Dos de estos tipos tienen PLAZO PROMETIDO POR ESCRITO en
 * la web —la eliminación de cuenta y la PQRS, quince días hábiles cada una—:
 * ahí enterarse tarde es incumplir una promesa pública.
 *
 * LO QUE SIGUE SIN HACER es responderle a quien escribió. Eso es otra cosa:
 * necesita una plantilla por tipo y decidir qué se promete en cada una.
 */
class LandingRequestController extends Controller
{
    /** Campos que ya tienen columna propia y no se repiten dentro de `payload`. */
    private const PROPIOS = [
        'nombre', 'contacto', 'barrio', 'mensaje',
        'tipo', 'motivo', 'origen', 'pagina',
        'consentimiento', 'politica_version', 'aceptado_en',
        'empresa', 'trampa', 'adjunto',
    ];

    public function store(SolicitudDesdeLaWebRequest $request)
    {
        /*
         * La validación es deliberadamente laxa con los campos de cada
         * formulario y estricta con lo que sostiene la ley y la integridad de
         * la tabla. Rechazar un envío porque la web añadió una pregunta que el
         * servidor no conoce sería perder exactamente lo que este endpoint
         * existe para no perder.
         */
        $datos = $request->validated();

        // La trampa. Se responde igual que en el caso bueno, a propósito.
        if (filled($request->input('empresa')) || filled($request->input('trampa'))) {
            Log::info('Solicitud de la web descartada por la trampa antispam', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Solicitud recibida.'], 201);
        }

        $tipo = LandingRequest::tipoDesde($datos['tipo'] ?? null, $datos['motivo'] ?? null);

        $contacto = trim($datos['contacto']);

        $solicitud = LandingRequest::create([
            'code' => LandingRequest::siguienteRadicado(),
            'type' => $tipo,
            'origin' => $datos['origen'] ?? null,
            'page' => $datos['pagina'] ?? null,
            'name' => $datos['nombre'] ?? null,
            'contact' => $contacto,
            // Se guarda aparte solo si de verdad es un correo: así el panel
            // puede ofrecer "responder" sin adivinar si eso es un WhatsApp.
            'contact_email' => filter_var($contacto, FILTER_VALIDATE_EMAIL) ? $contacto : null,
            'neighborhood' => $datos['barrio'] ?? null,
            'message' => $datos['mensaje'] ?? null,
            'payload' => $this->extras($request),
            // Solo la eliminación y la PQRS tienen plazo comprometido: los dos
            // están prometidos por escrito en la web (/eliminar-cuenta es la
            // página que revisa Google Play). Se fija al recibir y no se
            // recalcula.
            'due_at' => ($dias = LandingRequest::diasDePlazo($tipo))
                ? now()->addWeekdays($dias)
                : null,
            'policy_version' => $datos['politica_version'] ?? null,
            /*
             * El navegador manda la fecha en UTC (`toISOString`), y la base
             * guarda en la zona de la aplicación. Sin convertirla, una
             * autorización firmada a las 9 de la noche en Barranquilla se
             * guardaba como las 2 de la mañana del día siguiente: cinco horas
             * de diferencia en el dato que sirve justamente para demostrar
             * cuándo se autorizó.
             */
            'accepted_at' => isset($datos['aceptado_en'])
                ? Carbon::parse($datos['aceptado_en'])->setTimezone(config('app.timezone'))
                : now(),
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);

        $this->guardarAdjunto($request, $solicitud);

        /*
         * El aviso al equipo, FUERA de la peticion.
         *
         * Se despacha con la fila ya escrita y el adjunto ya guardado: si el
         * correo falla, la solicitud sigue ahi y en la bandeja del panel. Al
         * contrario --avisar primero-- un SMTP caido se llevaria por delante
         * justo lo que este endpoint existe para no perder.
         */
        AvisarDeSolicitudDeLaWeb::dispatch((int) $solicitud->getKey());

        return response()->json([
            'message' => 'Solicitud recibida.',
            'code' => $solicitud->code,
        ], 201);
    }

    /**
     * La foto o el comprobante, al disco privado.
     *
     * Solo se guarda en una PQRS: es el único formulario que lo pide, y un
     * archivo que llega en otro es un dato personal que nadie va a mirar.
     * Se guarda DESPUÉS de crear la fila, con el radicado en la ruta: si la
     * fila no se pudo crear, no queda un archivo huérfano de nadie.
     */
    private function guardarAdjunto(Request $request, LandingRequest $solicitud): void
    {
        $archivo = $request->file('adjunto');

        if (! $archivo || $solicitud->type !== 'pqrs') {
            return;
        }

        // Nombre al azar: el original puede traer el nombre de la persona.
        $ruta = $archivo->store(
            'solicitudes/'.$solicitud->code,
            LandingRequest::ADJUNTO_DISCO,
        );

        if (! $ruta) {
            // La PQRS ya quedó radicada; perder la foto no puede tumbarla. Se
            // deja rastro para que quien la atienda sepa que hubo un intento.
            Log::warning('No se pudo guardar el adjunto de una PQRS', [
                'code' => $solicitud->code,
            ]);

            return;
        }

        $solicitud->forceFill([
            'attachment_path' => $ruta,
            'attachment_name' => mb_substr($archivo->getClientOriginalName(), 0, 150),
            'attachment_mime' => $archivo->getMimeType(),
        ])->save();
    }

    /**
     * Todo lo que mandó el formulario y no tiene columna propia.
     *
     * Es lo que cambia de un formulario a otro: el nombre del negocio y su
     * tipo, si el domiciliario trabaja en una tienda y en cuál, el nombre del
     * conjunto y la relación con él. Se recorta cada valor porque lo que entra
     * acá no pasó por una regla de longitud.
     */
    private function extras(Request $request): array
    {
        $extras = [];

        foreach ($request->all() as $clave => $valor) {
            if (in_array($clave, self::PROPIOS, true)) {
                continue;
            }

            if (is_scalar($valor) && filled($valor)) {
                $extras[substr((string) $clave, 0, 40)] = substr((string) $valor, 0, 500);
            }
        }

        return $extras;
    }
}
