<?php

declare(strict_types=1);

namespace App\Http\Controllers\Domiciliary;

use App\Http\Controllers\Controller;
use App\Http\Requests\Domiciliary\FirmarContratoRequest;
use App\Http\Resources\Domiciliario\ContratoResource;
use App\Services\ContratoService;
use App\Services\MediaService;
use App\Support\ErrorParaElCliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * EL ACUERDO DE VINCULACIÓN, FIRMADO POR SU PROPIO DUEÑO
 *
 * Hasta ahora el acuerdo solo se podía firmar desde el panel de
 * administración: alguien del equipo abría la ficha del domiciliario, le pasaba
 * el computador y él trazaba la firma ahí. Eso significa que para vincularse
 * había que coincidir físicamente con alguien del equipo, y que la firma de
 * una persona quedaba capturada desde la sesión de otra.
 *
 * Acá lo firma él, desde su teléfono, la primera vez que entra.
 *
 * TRES COSAS QUE ESTO TIENE QUE SOSTENER, porque es un documento legal:
 *
 *  1. QUE FIRME LO QUE LEYÓ. El texto que devuelve `GET` sale de la MISMA
 *     plantilla que produce el PDF, no de una copia. Dos redacciones del mismo
 *     acuerdo se desincronizan en la primera corrección que alguien haga de un
 *     lado solo.
 *
 *  2. QUE SE SEPA DE DÓNDE SALIÓ LA FIRMA. El pie del PDF dice si se capturó
 *     en el panel y por quién, o en la aplicación por el propio trabajador y
 *     desde qué dirección IP. Sin eso, los dos caminos producen documentos
 *     indistinguibles.
 *
 *  3. QUE NO SE PUEDA REFIRMAR POR ENCIMA. Un acuerdo ya firmado no se vuelve
 *     a firmar desde acá: cambiarlo es cosa del equipo, con su constancia. Si
 *     se dejara, bastaría con entrar otra vez para reemplazar el documento que
 *     respalda una vinculación.
 */
class ContratoDelDomiciliarioController extends Controller
{
    public function __construct(
        private readonly ContratoService $contratos,
        private readonly MediaService $medios,
    ) {}

    /**
     * El enlace a SU acuerdo firmado.
     *
     * La cláusula de firma electrónica promete que puede descargarlo cuando
     * quiera, así que tiene que existir por dónde. Sin la promesa escrita
     * esto sería una comodidad; con ella es parte de lo que el documento
     * declara, y un acuerdo que describe algo que no se puede hacer vale
     * menos que uno que no lo menciona.
     */
    private function enlace(?int $mediaId): ?string
    {
        if (! $mediaId) {
            return null;
        }

        $clave = DB::table('media_files')->where('id', $mediaId)->value('object_key');

        return $clave ? $this->medios->url($clave) : null;
    }

    /**
     * Su ficha de domiciliario, o null si quien pregunta no lo es.
     *
     * Sale de la SESIÓN y nunca de la ruta: con un identificador en la
     * dirección, cualquiera podría leer —o firmar— el acuerdo de otro.
     */
    private function suyo(Request $request): ?object
    {
        return DB::table('domiciliary as d')
            ->leftJoin('user as u', 'u.user_id', '=', 'd.user_id')
            ->where('d.user_id', $request->user()->user_id)
            ->first([
                'd.domiciliary_id', 'd.user_id', 'd.document',
                'd.contract_signed_at', 'd.contract_city', 'd.contract_media_id',
                'u.name',
            ]);
    }

    /** El acuerdo para leerlo, y si ya está firmado. */
    public function mostrar(Request $request)
    {
        $d = $this->suyo($request);

        if (! $d) {
            return response()->json(['message' => 'Tu cuenta no es la de un domiciliario.'], 403);
        }

        return response()->json((new ContratoResource(
            $d,
            $this->enlace($d->contract_media_id ? (int) $d->contract_media_id : null),
            $this->contratos->comoTexto($d),
        ))->resolve());
    }

    /** Firmarlo. */
    public function firmar(FirmarContratoRequest $request)
    {
        $datos = $request->validated();

        $d = $this->suyo($request);

        if (! $d) {
            return response()->json(['message' => 'Tu cuenta no es la de un domiciliario.'], 403);
        }

        if ($d->contract_signed_at !== null) {
            return response()->json([
                'message' => 'Tu acuerdo ya está firmado. Si hay que cambiarlo, escríbenos.',
                'reason' => 'ya_firmado',
            ], 409);
        }

        $documentoNuevo = $datos['document'] ?? null;
        $d->document = $documentoNuevo ?: $d->document;

        if (! $d->document) {
            return response()->json([
                'message' => 'Escribe tu número de documento: el acuerdo lo lleva impreso.',
                'reason' => 'falta_documento',
            ], 422);
        }

        try {
            $resultado = $this->contratos->generar(
                $d,
                $datos['signature'],
                $datos['city'],
                // Sin administrador: no hay ninguno del otro lado.
                null,
                null,
                'en la aplicación por el propio trabajador, desde la dirección '
                    .($request->ip() ?: 'desconocida'),
            );
        } catch (RuntimeException $e) {
            /*
             * SOLO LO QUE EL SERVICIO LANZA A PROPOSITO.
             *
             * Esto atrapaba `\Throwable`, y eso convertia CUALQUIER fallo --el
             * disco lleno, R2 sin responder, la base caida-- en un 422 «tu dato
             * esta mal»: el telefono le decia al domiciliario que corrigiera
             * algo que estaba bien, con el texto crudo de la excepcion metido
             * en la pantalla, y la averia no llegaba a Sentry porque la
             * excepcion nunca subia al manejador.
             *
             * `ContratoService::generar()` solo lanza `RuntimeException`, y
             * siempre con un mensaje escrito para quien lo va a leer --«la
             * firma no se pudo leer: vuelve a trazarla»--. Lo demas sube, sale
             * 500, y alguien se entera.
             *
             * No es la regla de `AGENTS.md` sobre `catch (\Throwable)` --esa
             * habla de silenciar o de devolver 200--: es que un 422 afirma que
             * el cliente se equivoco, y de 52 `catch (\Throwable)` que hay en
             * `app/`, catorce mandan `getMessage()` al cliente. Este es uno.
             */
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        if ($documentoNuevo) {
            DB::table('domiciliary')
                ->where('domiciliary_id', $d->domiciliary_id)
                ->update(['document' => $documentoNuevo]);
        }

        return response()->json([
            'message' => 'Listo. Tu acuerdo quedó firmado y guardado.',
            'firmado_el' => $resultado['signed_at'],
            'url' => $resultado['url'],
        ], 201);
    }
}
