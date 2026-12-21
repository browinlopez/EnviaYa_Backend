<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Buyer\Buyer;
use App\Models\Buyer\ResidentialComplex;
use App\Models\Marketing\Promoter;
use App\Models\User;
use App\Models\User\UserAddress;
use App\Rules\CorreoReal;
use App\Services\Comercial\Captacion;
use App\Services\Conjuntos\CatalogoDelConjunto;
use App\Services\Identidad\EsperaDeVerificacion;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\ProgramaDeReferidos;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class RegistroController extends Controller
{
    use AyudasDeAcceso;

    // Registro
    public function register(Request $request)
    {
        /*
         * UNA COMPILACION ANTERIOR A LA CASILLA NO PUEDE ACEPTAR NADA.
         *
         * La autorizacion se empezo a exigir el 09/09/2026, y la version
         * publicada en las tiendas es la 1.0.8 del 23/08: no tiene la casilla,
         * asi que no manda el campo y no hay forma de que lo mande. Tampoco se
         * puede arreglar por aire: `expo-updates` entro despues de esa
         * compilacion, o sea que el binario que tiene la gente instalado ni
         * siquiera sabe buscar actualizaciones.
         *
         * A esa persona el mensaje normal —«falta la autorizacion»— le describe
         * una casilla que su pantalla no tiene. Lee que hizo algo mal, y no hay
         * nada que pueda hacer.
         *
         * Se distingue por la AUSENCIA del campo, que es lo unico que separa
         * una compilacion vieja de una nueva: la app de hoy lo manda siempre,
         * true o false. Las dos siguen recibiendo 422 y ninguna cuenta se crea
         * sin autorizacion; lo unico que cambia es que a la vieja se le dice
         * algo que puede hacer.
         *
         * Se retira cuando la version con la casilla lleve tiempo publicada.
         */
        if (! $request->has('consentimiento')) {
            return response()->json([
                'message' => 'Tu version de la app no permite completar el registro. Actualizala desde la tienda de aplicaciones y vuelve a intentarlo.',
                'errors' => [
                    'consentimiento' => [
                        'Tu version de la app no permite completar el registro. Actualizala desde la tienda de aplicaciones y vuelve a intentarlo.',
                    ],
                ],
            ], 422);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'string', 'email', new CorreoReal, 'unique:users,email'],
            'password' => 'required|string|min:6',
            'phone' => 'nullable|string|max:20',
            'belongs_to_complex' => 'boolean',
            'complex_id' => 'nullable|integer|exists:residential_complexes,id',
            /*
             * Dónde vive dentro del conjunto.
             *
             * Se piden en el registro porque es cuando la persona ya declaró
             * su conjunto; pedirlos después obliga a volver a preguntarle por
             * el contexto entero.
             *
             * Texto y no número: hay conjuntos con "Torre A" y apartamentos
             * como "502B".
             */
            'tower' => 'nullable|string|max:40',
            'apartment' => 'nullable|string|max:40',
            /*
             * LA AUTORIZACION DE TRATAMIENTO DE DATOS.
             *
             * La Ley 1581 la pide PREVIA, EXPRESA E INFORMADA, y pide poder
             * demostrarla. Aca no se pedia nada: se recogia nombre, telefono,
             * correo, direccion y ubicacion, y se ataba al historial de
             * compras, sin una casilla ni un enlace a la politica.
             *
             * `accepted` y no `boolean`: rechaza el false explicito igual que
             * el campo ausente, que es lo que corresponde a un consentimiento.
             * Mismo criterio que el formulario de la web, que ya lo exigia.
             */
            'consentimiento' => 'accepted',
            'politica_version' => 'nullable|string|max:20',
            'promoter_code' => 'nullable|string|max:20',
            // El código de quien lo invitó (P14). Código inválido no bloquea el registro.
            'referral_code' => 'nullable|string|max:16',
        ], [
            'consentimiento.accepted' => 'Falta la autorizacion de tratamiento de datos.',
        ]);

        /* Una torre que el conjunto no tiene: ver ResidentialComplex::torreValida. */
        if (! empty($validated['complex_id'])) {
            $c = ResidentialComplex::find($validated['complex_id']);
            if ($c && ! $c->torreValida($validated['tower'] ?? null)) {
                return response()->json([
                    'message' => "{$c->name} tiene {$c->towers_count} torres: revisa el número de la torre.",
                    'errors' => ['tower' => ['Esa torre no existe en el conjunto.']],
                ], 422);
            }
            if ($c && ! app(CatalogoDelConjunto::class)->admite((int) $c->id, $validated['tower'] ?? null, $validated['apartment'] ?? null)) {
                return CatalogoDelConjunto::apartamentoInventado($c, $validated['tower'] ?? null);
            }
        }

        /*
         * Quien autorizo, cuando y desde donde. Se toma del servidor y no del
         * cliente: una hora que manda el telefono no demuestra nada, porque el
         * telefono la elige. La IP y la version de la politica completan lo que
         * hace falta para responder «que acepto exactamente esta persona».
         */
        $huellaDelConsentimiento = [
            'policy_accepted_at' => now(),
            'policy_version' => $validated['politica_version'] ?? null,
            'policy_ip' => $request->ip(),
        ];

        try {
            $usuario = DB::transaction(function () use ($validated, $huellaDelConsentimiento) {

                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'phone' => $validated['phone'] ?? null,
                    'state' => true,
                    ...$huellaDelConsentimiento,
                ]);

                app(RolesDelUsuario::class)->asignar($user, RolesDelUsuario::COMPRADOR);

                Buyer::create([
                    'user_id' => $user->user_id,
                    'qualification' => 0.00,
                    'state' => true,
                    /*
                     * ESTA BANDERA NUNCA SE PONÍA.
                     *
                     * Se validaba, se usaba para decidir si crear la fila en
                     * `buyer_complex`… y no se guardaba. Todo comprador que
                     * declaraba vivir en un conjunto quedaba con la bandera en
                     * 0 mientras el pivote decía que sí. Dos fuentes que se
                     * contradicen desde siempre, y `AffiliationController` le
                     * mostraba al tendero la equivocada.
                     */
                    /*
                     * Con `??` y no directo: la regla es `boolean`, no
                     * `required`, asi que si el cliente no manda el campo la
                     * clave NO EXISTE en `$validated` y esto reventaba con
                     * «Undefined array key» — un 500 en el registro, que es la
                     * primera pantalla que toca cualquiera. Se comprobo contra
                     * el servidor de verdad.
                     */
                    'belongs_to_complex' => ! empty($validated['belongs_to_complex']) ? 1 : 0,
                ]);

                // Si vino con el código de otro Veci, queda atado como referido pendiente (P14).
                app(ProgramaDeReferidos::class)->registrarInvitacion($user->user_id, $validated['referral_code'] ?? null);

                // Con torre y apartamento, la dirección abre su residencia en el conjunto (ADR-008 §1).
                if (! empty($validated['belongs_to_complex']) && ! empty($validated['complex_id'])) {
                    /*
                     * Y su primera dirección, si dijo torre y apartamento.
                     *
                     * Sin esto, quien se registra declarando su conjunto
                     * tendría que volver a escribirlo todo la primera vez que
                     * pide: el conjunto quedaba anotado en el pivote y su
                     * dirección no existía.
                     *
                     * Hereda las coordenadas del conjunto. Son las buenas
                     * hasta que la edite en el mapa, y bastante mejores que
                     * dejarla sin punto: sin coordenadas el domiciliario no
                     * puede abrir la ruta.
                     */
                    if (! empty($validated['tower']) && ! empty($validated['apartment'])) {
                        $conjunto = ResidentialComplex::find($validated['complex_id']);

                        UserAddress::create([
                            'user_id' => $user->user_id,
                            'address' => $conjunto?->address ?: ($conjunto?->name ?: 'Conjunto'),
                            'complex_id' => $validated['complex_id'],
                            'tower' => $validated['tower'],
                            'apartment' => $validated['apartment'],
                            'latitude' => $conjunto?->latitude,
                            'longitude' => $conjunto?->longitude,
                            'municipality_id' => $conjunto?->municipality_id,
                            'state' => true,
                        ]);
                    }
                }

                // Si llegó un código de impulsador válido, queda atribuida la descarga.
                // La app manda el único código como referral_code; sirve para ambos caminos.
                $codigoImpulsor = $validated['promoter_code'] ?? $validated['referral_code'] ?? null;
                if (! empty($codigoImpulsor)) {
                    Promoter::atribuir($codigoImpulsor, $user->user_id);
                }

                // Sin código también cuenta: si un impulsador lo captó con este celular, se convierte y se le paga.
                app(Captacion::class)->convertirPorRegistro($user);

                return $user;
            });

            /*
             * EL CORREO SE MANDA FUERA DE LA TRANSACCION.
             *
             * Estaba dentro, y eso ataba la cuenta al SMTP: un tropiezo de
             * Gmail —o los cuatro segundos que tarda en una conexion mala—
             * hacia rodar atras el registro entero y devolvia un 500. La
             * persona se quedaba sin cuenta por algo que no tiene nada que ver
             * con crearla.
             *
             * Y si el envio falla, la cuenta YA EXISTE: se avisa de que el
             * correo no salio, en vez de negar el registro. Reenviarlo es un
             * boton; volver a registrarse con el mismo correo es un 409.
             */
            try {
                $this->sendVerificationEmail($usuario);
            } catch (\Throwable $e) {
                Log::error('No se pudo enviar la verificacion', [
                    'email' => $usuario->email,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'message' => 'Tu cuenta quedo creada, pero no pudimos enviarte el correo de verificacion. Pide que te lo reenviemos.',
                    'email_enviado' => false,
                    'espera' => app(EsperaDeVerificacion::class)->abrir($usuario),
                ], 201);
            }

            return response()->json([
                'message' => 'Registro exitoso. Revisa tu correo para verificar tu cuenta.',
                'email_enviado' => true,
                // Con ella la app entra sola cuando se abra el enlace: ver EsperaDeVerificacion.
                'espera' => app(EsperaDeVerificacion::class)->abrir($usuario),
            ], 201);
        } catch (QueryException $e) {
            // 1062 es el duplicado de MySQL; 23505, el de PostgreSQL.
            if (($e->errorInfo[1] ?? null) == 1062 || ($e->errorInfo[0] ?? null) === '23505') {
                return response()->json([
                    'message' => 'El correo ya está registrado',
                ], 409);
            }

            report($e);

            return response()->json(['message' => 'Error al registrar el usuario'], 500);
        }
    }
}
