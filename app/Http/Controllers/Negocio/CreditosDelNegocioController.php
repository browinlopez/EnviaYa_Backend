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
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\MediaService;
use App\Support\ErrorParaElCliente;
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
    public function __construct(
        private readonly CreditoDeTienda $creditos,
        private readonly MediaService $medios,
        private readonly SaldoAFavor $saldos,
    ) {}

    /**
     * El panorama y los clientes.
     *
     * Entran los afiliados —a quienes se les puede dar cupo— y también quien
     * ya no lo está pero todavía debe: dejar de verlo sería perder de vista
     * una deuda que sigue viva.
     */
    public function index(Request $request)
    {
        $negocioId = (int) $request->attributes->get('busines_id');

        $afiliados = BusinessUserAffiliation::where('business_id', $negocioId)->pluck('user_id');
        $empleados = BusinessUserAffiliation::where('business_id', $negocioId)->where('is_employee', true)->pluck('user_id');
        $conCupo = StoreCredit::where('business_id', $negocioId)->pluck('user_id');
        $saldos = $this->saldos->deLaTienda($negocioId);

        // Quien tiene saldo a favor también es cliente de la tienda, aunque no esté afiliado.
        $usuarios = User::whereIn('id', $afiliados->merge($conCupo)->merge(array_keys($saldos))->unique()->values())
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone']);

        $clientes = $usuarios->map(function (User $u) use ($negocioId, $afiliados, $saldos, $empleados) {
            return (new ClienteConCreditoResource(
                $u,
                cupo: $this->creditos->cupo($negocioId, (int) $u->user_id),
                afiliado: $afiliados->contains($u->user_id),
                saldoAFavor: $saldos[(int) $u->user_id] ?? 0.0,
                esEmpleado: $empleados->contains($u->user_id),
            ))->resolve();
        })->values();

        return response()->json([
            'resumen' => $this->creditos->resumenDeLaTienda($negocioId),
            'clientes' => $clientes,
        ]);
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
                $datos['como_pago'] ?? null,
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

        if (! $credito) {
            return response()->json([
                'cupo' => $this->creditos->cupo($negocioId, $userId),
                'movimientos' => [],
            ]);
        }

        $movimientos = StoreCreditMovement::where('store_credit_id', $credito->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'type', 'amount', 'sale_id', 'notes', 'receipt_media_id', 'created_at']);

        // Los comprobantes de una vez, no uno por movimiento.
        $archivos = DB::table('media_files')
            ->whereIn('id', $movimientos->pluck('receipt_media_id')->filter()->all())
            ->get(['id', 'object_key', 'original_name', 'mime_type'])
            ->keyBy('id');

        return response()->json([
            'cupo' => $this->creditos->cupo($negocioId, $userId),
            'movimientos' => $movimientos->map(fn ($m) => [
                'id' => $m->id,
                'tipo' => $m->tipoDeAntes(),
                'valor' => (float) $m->amount,
                'order_id' => $m->sale_id,
                'nota' => $m->notes,
                'fecha' => $m->created_at?->toIso8601String(),
                /* Sin enlace del bucket: el archivo se pide a
                   `movimientos/{id}/comprobante`, con la sesión del tendero. */
                'comprobante' => ($f = $archivos->get($m->receipt_media_id)) ? [
                    'nombre' => $f->original_name ?: basename($f->object_key),
                    'es_pdf' => $f->mime_type === 'application/pdf',
                ] : null,
            ]),
        ]);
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
