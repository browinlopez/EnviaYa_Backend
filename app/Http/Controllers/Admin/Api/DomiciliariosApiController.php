<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CrearDomiciliarioInternoRequest;
use App\Http\Requests\Admin\FirmarAcuerdoDelDomiciliarioRequest;
use App\Http\Resources\Domiciliario\ContratoFirmadoResource;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Queries\PedidosComoAntes;
use App\Queries\PedidosDelPanel;
use App\Services\ContratoService;
use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\MediaService;
use App\Services\VinculosDelRol;
use App\Support\ErrorParaElCliente;
use App\Support\RangoDeFechas;
use App\Support\SqlPortable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DomiciliariosApiController extends Controller
{
    public function domiciliaries(Request $request)
    {
        // El periodo filtra las entregas y lo ganado, no quién aparece: la lista es el equipo.
        return response()->json((new PedidosDelPanel)->resumenDomiciliarios(
            (int) $request->query('business_id') ?: null,
            RangoDeFechas::delPanel($request),
        ));

    }

    /**
     * Alta de un domiciliario.
     *
     * Un repartidor son DOS filas: la cuenta en `user` (rol 3) y su ficha en
     * `domiciliary`. Se admite crear la cuenta desde cero o vincular una que
     * ya exista, porque a veces la persona ya está registrada como comprador.
     */
    public function storeDomiciliary(CrearDomiciliarioInternoRequest $request)
    {
        $datos = $request->validated();

        $id = DB::transaction(function () use ($datos) {
            $userId = $datos['user_id'] ?? null;

            if ($userId) {
                if (DB::table('couriers')->where('user_id', $userId)->exists()) {
                    abort(422, 'Ese usuario ya está registrado como domiciliario.');
                }
            } else {
                $userId = DB::table('users')->insertGetId([
                    'name' => $datos['name'],
                    'email' => $datos['email'],
                    'password' => Hash::make($datos['password']),
                    'phone' => $datos['phone'] ?? null,
                    'status' => 1,
                    'qualification' => 0,
                    'email_verified_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Ficha y rol juntos, como el alta de usuarios: con el rol de comprador la app lo manda mal.
            app(VinculosDelRol::class)->crearPerfilSiFalta((int) $userId, RolesDelUsuario::DOMICILIARIO, $datos['document'] ?? null);
            app(RolesDelUsuario::class)->cambiar((int) $userId, RolesDelUsuario::DOMICILIARIO);
            DB::table('couriers')->where('user_id', $userId)->update(['is_available' => (bool) ($datos['available'] ?? false)]);

            $courierId = (int) DB::table('couriers')->where('user_id', $userId)->value('id');

            // Negocios asignados desde el alta (status 1 = activo en el pivote).
            foreach (array_unique(array_map('intval', $datos['business_ids'] ?? [])) as $bid) {
                DB::table('business_couriers')->updateOrInsert(
                    ['business_id' => $bid, 'courier_id' => $courierId],
                    ['status' => 1],
                );
            }
            app(EmpleadoComoCliente::class)->sincronizarDomiciliario($courierId);

            return $courierId;
        });

        return response()->json(['message' => 'Domiciliario creado.', 'domiciliary_id' => $id], 201);
    }

    /**
     * Ficha completa de un domiciliario.
     *
     * Devuelve todo lo que hace falta para juzgarlo de un vistazo: qué lleva
     * encima ahora, qué entregó últimamente, qué dicen de él y para qué
     * negocios trabaja. El panel lo abre en un solo modal, así que traerlo en
     * una sola respuesta evita cuatro peticiones en cascada.
     */
    public function showDomiciliary($id)
    {
        $panel = new PedidosDelPanel;

        $d = $panel->resumenDomiciliarios()->firstWhere('domiciliary_id', (int) $id);
        abort_if(! $d, 404, 'El domiciliario no existe.');

        $pedidos = fn () => $panel->ordenesBase()->where('o.domiciliary_id', (int) $id);

        $d->active_orders = $pedidos()
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            ->orderBy('o.sale_date')
            ->get();

        // Las últimas 20 entregas; el panel las pagina de a 10 (dos páginas).
        $d->recent_deliveries = $pedidos()
            ->where('o.state', OrdersSales::ENTREGADO)
            ->orderByDesc('o.delivery_date')
            ->limit(20)
            ->get();

        $d->reviews = DB::table('courier_reviews as r')
            ->leftJoin('buyers as b', 'b.id', '=', 'r.buyer_id')
            ->leftJoin('users as u', 'u.id', '=', 'b.user_id')
            ->where('r.courier_id', (int) $id)
            ->orderByDesc('r.id')
            ->limit(10)
            ->get([
                'r.id as reviews_id', 'r.qualification', 'r.comment', 'r.created_at',
                'u.name as author_name',
            ]);

        $d->businesses = DB::table('business_couriers as bd')
            ->leftJoin('businesses as b', 'b.id', '=', 'bd.business_id')
            ->where('bd.courier_id', (int) $id)
            ->where('bd.status', 1)
            ->get(['b.id as busines_id', 'b.name', 'b.logo', 'b.address']);

        // Solo los pedidos con las dos marcas: estimar las que faltan inventaría un dato.
        $d->avg_minutes = PedidosComoAntes::tabla()
            ->where('o.domiciliary_id', (int) $id)
            ->where('o.state', OrdersSales::ENTREGADO)
            ->whereNotNull('o.dispatched_at')
            ->whereNotNull('o.delivery_date')
            ->avg(DB::raw(SqlPortable::minutosEntre('o.dispatched_at', 'o.delivery_date')));

        $d->contract = $this->contratoDe($d);

        return response()->json($d);
    }

    /* ==================================================================
       ACUERDO DE VINCULACIÓN
       ================================================================== */

    /** Datos del contrato archivado, o null si todavía no ha firmado. */
    private function contratoDe(object $d): ?array
    {
        if (! $d->contract_media_id) {
            return null;
        }

        $archivo = DB::table('media_files')->where('id', $d->contract_media_id)->first();

        // El archivo pudo borrarse desde la sección de documentos: entonces la
        // ficha debe decir que no hay contrato, no enlazar a un objeto muerto.
        if (! $archivo) {
            return null;
        }

        return (new ContratoFirmadoResource(
            $archivo,
            url: app(MediaService::class)->url($archivo->object_key),
            firmadoEl: $d->contract_signed_at,
            ciudad: $d->contract_city,
        ))->resolve();
    }

    /**
     * Genera el acuerdo de vinculación con la firma trazada en el panel.
     *
     * Se rehace desde cero cada vez: firmar de nuevo produce un documento
     * nuevo con su fecha, y el anterior se conserva en la carpeta de la
     * persona porque un acuerdo firmado no se sobrescribe.
     */
    public function signContract(FirmarAcuerdoDelDomiciliarioRequest $request, $id, ContratoService $contratos)
    {
        $datos = $request->validated();

        $d = DB::table('couriers as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.id', (int) $id)
            ->first(['d.id as domiciliary_id', 'd.user_id', 'd.document', 'u.name']);

        abort_if(! $d, 404, 'El domiciliario no existe.');

        // El documento corregido se usa para el acuerdo, pero NO se guarda
        // todavía: si la firma resulta inválida, la ficha no puede quedarse
        // con una cédula que nadie llegó a confirmar.
        $documentoNuevo = $datos['document'] ?? null;
        $d->document = $documentoNuevo ?: $d->document;

        if (! $d->document) {
            return response()->json([
                'message' => 'Registra el documento de identidad antes de firmar: el acuerdo lo lleva impreso.',
            ], 422);
        }

        try {
            $resultado = $contratos->generar(
                $d,
                $datos['signature'],
                $datos['city'],
                $request->user()->user_id ?? null,
                $request->user()->name ?? null,
                /*
                 * La IP tambien por este camino. La clausula de firma
                 * electronica dice que el documento deja constancia de la
                 * direccion desde la que se firmo, y eso tiene que ser cierto
                 * se firme donde se firme: si solo lo fuera para la app, el
                 * acuerdo estaria describiendo un mecanismo que la mitad de
                 * los documentos no tiene.
                 */
                'en el panel de administración por '.($request->user()->name ?: 'el equipo')
                    .', desde la dirección '.($request->ip() ?: 'desconocida'),
            );
        } catch (RuntimeException $e) {
            // Gemela de la del acuerdo firmado desde la app.
            // `ContratoService::generar()` solo lanza `RuntimeException`, y
            // siempre con un mensaje para quien lo lee. Lo demas sube.
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        if ($documentoNuevo) {
            DB::table('couriers')->where('id', (int) $id)->update(['document' => $documentoNuevo]);
        }

        return response()->json([
            'message' => 'Acuerdo de vinculación firmado y archivado.',
            'contract' => $resultado,
        ], 201);
    }

    public function updateDomiciliary(Request $request, $id)
    {
        $domiciliario = DB::table('couriers')->where('id', (int) $id)->first();
        abort_if(! $domiciliario, 404, 'El domiciliario no existe.');

        $datos = $request->validate([
            'available' => 'sometimes|boolean',
            'document' => 'sometimes|nullable|string|max:50',
            'state' => 'sometimes|boolean',
            // Bloqueo de la CUENTA: impide entrar a la app. No es lo mismo
            // que `available`, que solo dice si hoy acepta pedidos.
            'blocked' => 'sometimes|boolean',
            // Datos de la cuenta y negocios asignados (edición desde el panel).
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'business_ids' => 'sometimes|array',
            'business_ids.*' => 'integer|exists:businesses,id',
        ]);

        if (array_key_exists('blocked', $datos)) {
            $bloquear = (bool) $datos['blocked'];
            unset($datos['blocked']);

            $huerfanos = $this->enCurso((int) $id);

            DB::transaction(function () use ($bloquear, $domiciliario, $id) {
                DB::table('users')->where('id', $domiciliario->user_id)->update(['status' => $bloquear ? 0 : 1]);

                if ($bloquear) {
                    // Sin revocar los tokens, quien ya tenía la sesión abierta
                    // sigue operando: el bloqueo solo aplicaría al próximo
                    // inicio de sesión, que puede no llegar nunca.
                    DB::table('personal_access_tokens')
                        ->where('tokenable_type', User::class)
                        ->where('tokenable_id', $domiciliario->user_id)
                        ->delete();

                    // Y se saca de la rueda de asignación, para que ningún
                    // tendero le despache mientras está bloqueado.
                    DB::table('couriers')->where('id', $id)->update(['is_available' => false]);
                }
            });

            $respuesta = $this->showDomiciliary($id);

            // Bloquear a alguien que lleva pedidos encima los deja sin
            // repartidor: se avisa para que se reasignen, en vez de dejar que
            // se descubra cuando el cliente reclame.
            if ($bloquear && $huerfanos > 0) {
                $cuerpo = $respuesta->getData(true);
                $cuerpo['warning'] = "Quedaron {$huerfanos} pedido(s) en curso sin repartidor. Hay que reasignarlos.";
                $cuerpo['orphaned_orders'] = $huerfanos;

                return response()->json($cuerpo);
            }

            return $respuesta;
        }

        // Ponerlo como no disponible mientras carga pedidos dejaría entregas
        // huérfanas: el domiciliario ya no aparece para asignar, pero sigue
        // teniendo pedidos encima.
        if (array_key_exists('available', $datos) && ! $datos['available']) {
            $activos = $this->enCurso((int) $id);

            if ($activos > 0) {
                return response()->json([
                    'message' => "No se puede marcar como no disponible: tiene {$activos} entrega(s) en curso.",
                ], 422);
            }
        }

        // La ficha V3 se llama distinto: `available` es `is_available` y `state` es `status`.
        $columnas = array_filter([
            'is_available' => array_key_exists('available', $datos) ? (bool) $datos['available'] : null,
            'document' => $datos['document'] ?? null,
            'status' => array_key_exists('state', $datos) ? (int) $datos['state'] : null,
        ], fn ($v) => $v !== null);

        if (array_key_exists('document', $datos)) {
            $columnas['document'] = $datos['document'];
        }

        // Nombre y teléfono viven en `users`, no en `couriers`.
        $cuenta = [];
        if (array_key_exists('name', $datos)) {
            $cuenta['name'] = $datos['name'];
        }
        if (array_key_exists('phone', $datos)) {
            $cuenta['phone'] = $datos['phone'];
        }
        if ($cuenta) {
            DB::table('users')->where('id', $domiciliario->user_id)->update($cuenta);
        }

        // Lo que no venga en la lista se apaga (status 0) en vez de borrar la fila; lo enviado se reactiva.
        if (array_key_exists('business_ids', $datos)) {
            $ids = array_values(array_unique(array_map('intval', $datos['business_ids'])));
            DB::transaction(function () use ($id, $ids) {
                DB::table('business_couriers')->where('courier_id', (int) $id)->update(['status' => 0]);
                foreach ($ids as $bid) {
                    DB::table('business_couriers')->updateOrInsert(
                        ['business_id' => $bid, 'courier_id' => (int) $id],
                        ['status' => 1],
                    );
                }
                app(EmpleadoComoCliente::class)->sincronizarDomiciliario((int) $id);
            });
        }

        if ($columnas) {
            DB::table('couriers')->where('id', (int) $id)->update($columnas);
        }

        return $this->showDomiciliary($id);
    }

    private function enCurso(int $id): int
    {
        return PedidosComoAntes::tabla()->where('o.domiciliary_id', $id)->whereIn('o.state', OrdersSales::ACTIVOS)->count();
    }
}
