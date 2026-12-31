<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\RegistrarVisitanteRequest;
use App\Jobs\AvisarAlConjunto;
use App\Models\Buyer\ResidentialComplex;
use App\Models\Conjunto\ComplexEntry;
use App\Models\Conjunto\ComplexNoticeSetting;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\RegistroDeVisita;
use App\Queries\LibroDeLaPorteria;
use App\Services\Conjuntos\AlarmaDeVehiculos;
use App\Services\Conjuntos\InvitacionesDeVisita;
use App\Services\Conjuntos\UnidadDelConjunto;
use App\Services\PulsoDelConjunto;
use App\Support\Enmascarar;
use App\Support\FechaIso;
use App\Support\FiltroDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Control de acceso de quien NO es usuario de la plataforma.
 *
 * Visitas, personal de servicio, contratistas, mudanzas, y los domicilios de
 * otras plataformas. Todo eso pasa por la portería del conjunto y hasta ahora
 * no dejaba rastro: el panel sólo sabía de domiciliarios de VeciPa'Ya, que son
 * una fracción del movimiento real del edificio.
 *
 * NO SE CREA NINGUNA CUENTA. Quien viene hoy a ver a su hermana no es —ni
 * tiene por qué ser— usuario de VeciPa'Ya. Sus datos viven en la entrada, que
 * es el hecho que importa: entró, a esta hora, a este apartamento, y lo
 * autorizó fulano. Una tabla de visitantes se llenaría de filas de un solo uso
 * con nombres mal escritos que nadie deduplica.
 *
 * Por lo mismo NO hay verificación posible: acá no se comprueba nada contra el
 * sistema, se ANOTA lo que el celador ve. Quien decide si pasa es él, con el
 * citófono en la mano. El panel le da el libro, no el criterio.
 */
class VisitantesController extends Controller
{
    /*
     * PUBLICA porque la lee `RegistrarVisitanteRequest`, que es quien valida
     * el campo. El vocabulario es de este controlador; la regla que lo aplica
     * vive en el FormRequest y lo lee de aqui en vez de repetirlo.
     */
    public const CLASES = ['visitante', 'servicio', 'domicilio_externo'];

    public function registrar(RegistrarVisitanteRequest $request)
    {
        $complexId = (int) $request->attributes->get('complex_id');

        /*
         * Las reglas de campo viven en `RegistrarVisitanteRequest` —§04— y lo
         * que sigue aqui abajo NO se movio con ellas: pregunta a la base si
         * este conjunto exige constancia, y traerlo al FormRequest cambiaria
         * el texto de los dos mensajes. Esta explicado en esa clase.
         */
        $datos = $request->validated();

        if (! empty($datos['registration_id'])) {
            return $this->registrarInvitado($request, $complexId, (int) $datos['registration_id'], $datos['vehicle_plate'] ?? null, $datos['notes'] ?? null);
        }
        unset($datos['registration_id']);

        /*
         * El conjunto puede exigir que quede CONSTANCIA de quién dio permiso.
         *
         * Ojo con el nombre de la columna, `require_authorization`: esto no
         * autoriza nada. Obliga al celador a escribir un nombre, y nada
         * comprueba que esa persona dijera que sí — es el registro de una
         * llamada al citófono. Una autorización de verdad exige que el
         * residente actúe, y eso está diseñado y sin construir.
         *
         * Se comprueba acá y no en el navegador: la regla es del edificio y
         * tiene que valer aunque la petición venga de otro sitio.
         */
        $exige = (bool) DB::table('residential_complexes')
            ->where('id', $complexId)
            ->value('requires_authorization');

        if ($exige && empty($datos['authorized_by'])) {
            return response()->json([
                'message' => 'Este conjunto exige dejar constancia de quién dio permiso. Anota quién autorizó.',
                'errors' => ['authorized_by' => ['Falta anotar quién dio permiso.']],
            ], 422);
        }

        // La V3 guarda el apartamento como unidad del conjunto: se busca o se crea, como la dirección.
        $unidad = app(UnidadDelConjunto::class)->buscarOCrear($complexId, $datos['tower'] ?? null, $datos['apartment'] ?? null);
        $fila = array_diff_key($datos, ['tower' => 1, 'apartment' => 1, 'kind' => 1]);

        $id = DB::table('complex_entries')->insertGetId($fila + [
            'complex_id' => $complexId,
            'complex_unit_id' => $unidad,
            'kind' => LibroDeLaPorteria::clase($datos['kind']),
            'method' => LibroDeLaPorteria::metodo('manual'),
            'registered_by' => $request->user()->user_id,
            // Al segundo, como la salida: con microsegundos, salir en ese segundo violaría el CHECK.
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => 'Entrada registrada.',
            'entry_id' => $id,
        ], 201);
    }

    // Apartamento, nombre y quién autorizó salen de la invitación, no de lo que mande el panel.
    private function registrarInvitado(Request $request, int $complexId, int $registroId, ?string $placa, ?string $notas): JsonResponse
    {
        return DB::transaction(function () use ($request, $complexId, $registroId, $placa, $notas) {
            $registro = RegistroDeVisita::with('invitacion')->lockForUpdate()->find($registroId);
            $i = $registro?->invitacion;
            $vale = $registro && $i && $i->complex_id === $complexId && $i->cancelled_at === null && $registro->anonymized_at === null
                && $i->visit_date->isToday() && app(InvitacionesDeVisita::class)->sigueSiendoResidente($i);
            if (! $vale) {
                return response()->json(['message' => 'Esa invitación no vale hoy en este conjunto. Llama al apartamento.'], 404);
            }
            if (DB::table('complex_entries')->where('visit_registration_id', $registro->id)->whereNull('exited_at')->exists()) {
                return response()->json(['message' => "{$registro->name} ya está adentro. Si ya salió, márcale la salida.", 'reason' => 'ya_adentro'], 409);
            }

            $residente = (string) DB::table('users')->where('id', $i->user_id)->value('name');
            $id = DB::table('complex_entries')->insertGetId([
                'complex_id' => $complexId, 'complex_unit_id' => $i->complex_unit_id, 'visit_registration_id' => $registro->id,
                'kind' => LibroDeLaPorteria::clase('visitante'), 'method' => LibroDeLaPorteria::metodo('manual'),
                'visitor_name' => $registro->name, 'visitor_document' => $registro->document, 'visitor_phone' => $registro->phone,
                'vehicle_plate' => $placa ?: $registro->plate, 'notes' => $notas,
                'authorized_by' => Str::limit($residente, 100, '').' (enlace de la app)',
                'registered_by' => $request->user()->user_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            AvisarAlConjunto::dispatch([$i->user_id], 'visita_llego', "{$registro->name} ya entró al conjunto y va para tu apartamento.",
                ['complex_id' => $complexId, 'invitation_id' => $i->id])->afterCommit();

            return response()->json(['message' => 'Entrada registrada. Ya le avisamos al residente.', 'entry_id' => $id], 201);
        });
    }

    /**
     * Marcar la salida.
     *
     * Sin esto el libro no puede responder «¿cuánta gente hay adentro ahora?»,
     * que es la pregunta que más se hace en una portería. Sirve para las dos
     * clases de entrada: un domiciliario también sale.
     */
    public function salida(Request $request, int $id)
    {
        $complexId = (int) $request->attributes->get('complex_id');

        $entrada = ComplexEntry::query()
            ->where('id', $id)
            ->where('complex_id', $complexId)
            ->first();

        // 404 y no 403: confirmar que existe pero es de otro conjunto ya sería
        // decir algo del edificio del vecino.
        if (! $entrada) {
            return response()->json(['message' => 'Esa entrada no es de tu conjunto.'], 404);
        }

        if ($entrada->exited_at) {
            /*
             * No se pisa la salida anterior. La primera es la que ocurrió; una
             * segunda pulsación —por duda o por doble clic— reescribiría la
             * hora y falsearía cuánto tiempo estuvo adentro.
             */
            return response()->json([
                'message' => 'Esa salida ya estaba registrada.',
                'exited_at' => FechaIso::de($entrada->exited_at),
            ], 409);
        }

        // Por el modelo y no con `DB::table`: así la salida queda en `audits`
        // con su valor anterior y el nuevo (ver `ComplexEntry`).
        $entrada->forceFill([
            'exited_at' => now()->toDateTimeString(),
            'exit_registered_by' => $request->user()->user_id,
        ])->save();

        return response()->json(['message' => 'Salida registrada.']);
    }

    /** Quién está adentro ahora mismo: entró y no ha salido. */
    public function adentro(Request $request)
    {
        $complexId = (int) $request->attributes->get('complex_id');
        $enmascarar = $request->attributes->get('complex_role') !== ComplexStaff::DUENO;

        // Pasado su umbral (minutos el domiciliario, horas la visita) la entrada sale `demorado`.
        $umbrales = ResidentialComplex::umbralesDeAlerta($complexId);
        $ahora = now();

        $regla = ComplexNoticeSetting::de($complexId);
        $filas = LibroDeLaPorteria::entradas('e')
            ->where('e.complex_id', $complexId)
            ->whereNull('e.exited_at')
            /*
             * Sólo las de hoy. Una entrada de hace tres días sin salida no es
             * alguien que lleva tres días adentro: es una salida que nadie
             * anotó. Arrastrarlas haría crecer el conteo para siempre y la
             * cifra dejaría de significar nada.
             */
            // Como rango y no `whereDate`: ver `FiltroDeFechas`. Medido
            // sobre esta misma tabla, 1388 filas abiertas contra 1.
            ->where(fn ($q) => $q
                ->where(fn ($hoy) => FiltroDeFechas::unDia($hoy, 'e.created_at', now()))
                ->orWhere(fn ($carros) => AlarmaDeVehiculos::siguenAdentro($carros)))
            ->leftJoin('couriers as d', 'd.id', '=', 'e.domiciliary_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->orderByDesc('e.created_at')
            ->get([
                'e.id', 'e.kind', 'e.method', 'e.created_at', 'e.orders_count',
                'e.tower', 'e.apartment', 'e.visitor_company', 'e.vehicle_plate', 'e.orders',
                DB::raw('COALESCE(u.name, e.visitor_name) as nombre'),
                DB::raw('COALESCE(d.document, e.visitor_document) as documento'),
            ])
            ->map(function ($e) use ($enmascarar, $umbrales, $ahora, $regla) {
                $e->destino = PulsoDelConjunto::destinoDe($e);
                unset($e->orders);

                $e->minutos_adentro = max(0, (int) floor(($ahora->getTimestamp() - strtotime((string) $e->created_at)) / 60));
                $e->demorado = $e->minutos_adentro >= ResidentialComplex::minutosDeAlerta($umbrales, $e->kind);
                $alarma = AlarmaDeVehiculos::de($e, $regla);
                $e->alarma_vehiculo = $alarma['alarma_vehiculo'];
                $e->alarma_desde = $alarma['alarma_desde'];
                $e->created_at = FechaIso::de($e->created_at);

                // Lo mismo que en el libro de entradas: el celador ve los
                // cuatro últimos, el administrador el dato completo.
                if ($enmascarar) {
                    $e->documento = Enmascarar::ultimos4($e->documento);
                }

                return $e;
            });

        return response()->json([
            'data' => $filas,
            // `horas_alerta` sigue por la app y el panel ya publicados; es el umbral de las visitas.
            'horas_alerta' => intdiv($umbrales['visita'], 60),
            'minutos_alerta_domiciliario' => $umbrales['domiciliario'],
            'demorados' => $filas->where('demorado', true)->count(),
            'alarmas_vehiculo' => $filas->where('alarma_vehiculo', true)->count(),
        ]);
    }
}
