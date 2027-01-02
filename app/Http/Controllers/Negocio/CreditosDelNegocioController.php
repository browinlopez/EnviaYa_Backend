<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\AbonarAlFiadoRequest;
use App\Http\Requests\Negocio\AsignarCupoDeFiadoRequest;
use App\Http\Resources\Credito\ClienteConCreditoResource;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\StoreCredit;
use App\Models\Operacion\StoreCreditMovement;
use App\Models\User;
use App\Queries\VentasDelNegocio;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\FormasDePagoDelMostrador;
use App\Services\MediaService;
use App\Services\Negocios\ModulosDeLaTienda;
use App\Services\Negocios\PermisosDelAdministrador;
use App\Support\ErrorParaElCliente;
use App\Support\PaginaOpcional;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * EL CRÉDITO QUE LA TIENDA LE DA A SUS CLIENTES, DESDE LA TIENDA.
 *
 * Todo bajo el middleware `negocio`: la tienda sale de la sesión y nunca del
 * cuerpo, así que no se puede fiar a nombre de otra ni ver los cupos de otra.
 */
class CreditosDelNegocioController extends Controller
{
    // `como_pago` de antes: efectivo y transferencia, sin revisar los medios activos como entonces.
    private const MEDIOS_DE_ANTES = ['efectivo' => CreditoDeTienda::EFECTIVO, 'transferencia' => VentasDelNegocio::TRANSFERENCIA];

    public function __construct(
        private readonly CreditoDeTienda $creditos,
        private readonly MediaService $medios,
        private readonly SaldoAFavor $saldos,
        private readonly FormasDePagoDelMostrador $formas,
    ) {}

    /** Con qué puede pagar el cliente su abono: los medios activos de la tienda, sin el fiado. */
    public function mediosDeAbono(Request $request)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        return response()->json(['data' => $this->formas->paraAbonos($negocioId, self::quien($request))]);
    }

    private static function quien(Request $request): ?int
    {
        $id = $request->user()?->user_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * El panorama y los clientes.
     *
     * Entran los afiliados —a quienes se les puede dar cupo— y también quien
     * ya no lo está pero todavía debe: dejar de verlo sería perder de vista
     * una deuda que sigue viva.
     */
    // Las cifras del fiado de cada cliente: fuera de la lista cuando no se ven.
    private const CIFRAS_DEL_FIADO = ['limite' => true, 'usado' => true, 'disponible' => true];

    public function index(Request $request)
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        // Quien entra por «Clientes» sin «Fiado», o con el módulo apagado, ve la lista sin cifras.
        $conFiado = ! ModulosDeLaTienda::apagado($negocioId, 'creditos')
            && PermisosDelAdministrador::tiene($request, 'fiado');

        $afiliados = BusinessUserAffiliation::where('business_id', $negocioId)->pluck('user_id');
        $empleados = BusinessUserAffiliation::where('business_id', $negocioId)->where('is_employee', true)->pluck('user_id');
        $conCupo = StoreCredit::where('business_id', $negocioId)->pluck('user_id');
        $saldos = $this->saldos->deLaTienda($negocioId);

        // Quien tiene saldo a favor también es cliente de la tienda, aunque no esté afiliado.
        $consulta = User::whereIn('id', $afiliados->merge($conCupo)->merge(array_keys($saldos))->unique()->values())
            ->orderBy('name')->orderBy('id')
            ->select(['id', 'name', 'email', 'phone']);
        $meta = null;
        if (PaginaOpcional::pideTanda($request)) {
            $meta = PaginaOpcional::metaDePagina(PaginaOpcional::numero($request), PaginaOpcional::tamano($request),
                (clone $consulta)->toBase()->getCountForPagination());
            $consulta->forPage($meta['page'], $meta['per_page']);
        }
        $usuarios = $consulta->get();
        // Los cupos de todos en una consulta: antes era una por cliente.
        $cupos = $this->creditos->cuposDe($negocioId, $usuarios->map(fn (User $u) => (int) $u->user_id)->all());
        $sinCupo = ['limite' => 0.0, 'usado' => 0.0, 'disponible' => 0.0];

        $clientes = $usuarios->map(function (User $u) use ($afiliados, $saldos, $empleados, $cupos, $sinCupo, $conFiado) {
            $fila = (new ClienteConCreditoResource(
                $u,
                cupo: $cupos[(int) $u->user_id] ?? $sinCupo,
                afiliado: $afiliados->contains($u->user_id),
                saldoAFavor: $saldos[(int) $u->user_id] ?? 0.0,
                esEmpleado: $empleados->contains($u->user_id),
            ))->resolve();

            return $conFiado ? $fila : array_diff_key($fila, self::CIFRAS_DEL_FIADO);
        })->values();

        $resumen = $conFiado ? $this->creditos->resumenDeLaTienda($negocioId) : null;

        return response()->json($meta === null
            ? ['resumen' => $resumen, 'clientes' => $clientes]
            : ['resumen' => $resumen, 'data' => $clientes->all(), 'meta' => $meta]);
    }

    /** Fijar (o cambiar) el cupo de un cliente. Cero lo deja sin crédito. */
    public function asignar(AsignarCupoDeFiadoRequest $request, int $userId)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        $datos = $request->validated();

        try {
            $this->creditos->asignar($negocioId, $userId, (float) $datos['credit_limit'], $request->user()?->user_id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json([
            'message' => 'Cupo guardado.',
            'cupo' => $this->creditos->cupo($negocioId, $userId),
            'resumen' => $this->creditos->resumenDeLaTienda($negocioId),
        ]);
    }

    /** El cliente le pagó a la tienda: se libera ese valor de su cupo. */
    public function abonar(AbonarAlFiadoRequest $request, int $userId)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        $datos = $request->validated();

        /*
         * El archivo se sube ANTES de registrar el abono: si falla la subida,
         * no queda un abono que dice tener comprobante y no lo tiene. Si falla
         * el abono después, queda un archivo suelto, que es el mal menor.
         */
        /*
         * Primero, que el cliente tenga crédito EN ESTA TIENDA. Sin esto el
         * archivo se subía a la carpeta de cualquier usuario del sistema y
         * quedaba suelto cuando el abono fallaba después.
         */
        if (! StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->exists()) {
            return response()->json(['message' => 'Ese cliente no tiene crédito en tu negocio.'], 422);
        }

        $medio = isset($datos['payment_method_id']) ? (int) $datos['payment_method_id']
            : (self::MEDIOS_DE_ANTES[$datos['como_pago'] ?? ''] ?? null);

        if (isset($datos['payment_method_id']) && ! $this->formas->sirveParaAbonar($negocioId, self::quien($request), (int) $medio)) {
            return response()->json([
                'message' => 'Ese medio de pago no está activo en tu tienda. Escoge otro.',
                'errors' => ['payment_method_id' => ['Ese medio de pago no está activo en tu tienda. Escoge otro.']],
            ], 422);
        }

        $mediaId = null;
        if ($request->hasFile('comprobante')) {
            if (! $this->medios->configurado()) {
                return response()->json([
                    'message' => 'No se pudo guardar el comprobante: el almacenamiento de archivos no está configurado.',
                ], 503);
            }

            try {
                $archivo = $this->medios->subir(
                    'usuarios',
                    $userId,
                    User::whereKey($userId)->value('name'),
                    $request->file('comprobante'),
                    'documentos',
                    $request->user()?->user_id,
                );
                $mediaId = (int) $archivo['id'];
            } catch (RuntimeException $e) {
                // MediaService explica sus fallos en español; cualquier otra
                // excepción la atiende el manejador general sin detalles.
                return response()->json(['message' => 'No se pudo guardar el comprobante. '.ErrorParaElCliente::mensaje($e, 'Inténtalo de nuevo.')], 422);
            }
        }

        try {
            $this->creditos->abonar(
                $negocioId,
                $userId,
                (float) $datos['amount'],
                $request->user()?->user_id,
                $datos['notes'] ?? null,
                $mediaId,
                $medio,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json([
            'message' => 'Abono registrado.',
            'cupo' => $this->creditos->cupo($negocioId, $userId),
            'resumen' => $this->creditos->resumenDeLaTienda($negocioId),
        ], 201);
    }

    /** El historial de un cliente: qué compró a crédito y qué ha abonado. */
    public function movimientos(Request $request, int $userId)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        $credito = StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->first();

        $paginado = PaginaOpcional::pideTanda($request);
        if (! $credito) {
            return response()->json(['cupo' => $this->creditos->cupo($negocioId, $userId)]
                + ($paginado ? ['data' => [], 'meta' => ['per_page' => PaginaOpcional::tamano($request), 'next_cursor' => null, 'has_more' => false]]
                    : ['movimientos' => []]));
        }

        $consulta = StoreCreditMovement::where('store_credit_id', $credito->id)->orderByDesc('id')
            ->select(['id', 'type', 'amount', 'sale_id', 'notes', 'receipt_media_id', 'created_at']);
        // Con cursor se llega hasta el primero; sin él, los cien últimos de siempre.
        $pagina = $paginado ? PaginaOpcional::porCursor($request, $consulta) : null;
        $movimientos = $pagina ? collect($pagina['data']) : $consulta->limit(100)->get();

        // Los comprobantes de una vez, no uno por movimiento.
        $archivos = DB::table('media_files')
            ->whereIn('id', $movimientos->pluck('receipt_media_id')->filter()->all())
            ->get(['id', 'object_key', 'original_name', 'mime_type'])
            ->keyBy('id');

        $filas = $movimientos->map(fn ($m) => [
            'id' => $m->id,
            'tipo' => $m->tipoDeAntes(),
            'valor' => (float) $m->amount,
            'order_id' => $m->sale_id,
            'nota' => $m->notes,
            'fecha' => $m->created_at?->toIso8601String(),
            // Sin enlace del bucket: se pide a `movimientos/{id}/comprobante` con la sesión del tendero.
            'comprobante' => ($f = $archivos->get($m->receipt_media_id)) ? [
                'nombre' => $f->original_name ?: basename($f->object_key),
                'es_pdf' => $f->mime_type === 'application/pdf',
            ] : null,
        ]);
        $cupo = $this->creditos->cupo($negocioId, $userId);

        return response()->json($pagina
            ? ['cupo' => $cupo, 'data' => $filas->all(), 'meta' => $pagina['meta']]
            : ['cupo' => $cupo, 'movimientos' => $filas]);
    }

    /** El comprobante de un abono, para verlo en el panel. Solo de esta tienda. */
    public function comprobante(Request $request, int $userId, int $movimientoId)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        $credito = StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->firstOrFail();
        $mediaId = StoreCreditMovement::where('store_credit_id', $credito->id)
            ->where('id', $movimientoId)
            ->value('receipt_media_id');

        abort_unless($mediaId, 404, 'Este abono no tiene comprobante.');

        return $this->medios->entregar((int) $mediaId);
    }
}
