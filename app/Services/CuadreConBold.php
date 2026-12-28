<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Payment\PaymentRefund;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

// ADR-009 hecho 42: nuestro cliente de Bold no lista transacciones; se pregunta por cada cobro.
class CuadreConBold
{
    public const PROVEEDOR = 'bold';

    private const ZONA = 'America/Bogota';

    public function __construct(private readonly BoldService $bold, private readonly BoldDatafono $datafono) {}

    /** @return array{id: int, cuadrados: int, diferencias: int, pendientes: int} */
    public function cuadrar(CarbonInterface $dia, ?int $porQuien = null): array
    {
        $fecha = $dia->toDateString();
        DB::table('reconciliations')->insertOrIgnore([
            'provider' => self::PROVEEDOR, 'period_start' => $fecha, 'period_end' => $fecha, 'created_by' => $porQuien,
        ]);
        $id = (int) DB::table('reconciliations')->where('provider', self::PROVEEDOR)
            ->where('period_start', $fecha)->where('period_end', $fecha)->value('id');

        foreach ($this->cobrosDelDia($fecha) as $cobro) {
            $this->guardar($id, $cobro->provider_reference, $this->renglonDelCobro($cobro));
        }

        foreach ($this->devolucionesDelDia($fecha) as $devolucion) {
            $this->guardar($id, 'refund:'.$devolucion->id, $this->renglonDeLaDevolucion($devolucion));
        }

        self::cerrarSiCuadra($id);

        return self::resumen($id);
    }

    /** @return array{id: int, cuadrados: int, diferencias: int, pendientes: int} */
    public static function resumen(int $id): array
    {
        $r = DB::table('reconciliation_items')->where('reconciliation_id', $id)->selectRaw(
            "COUNT(*) FILTER (WHERE status = 'matched') AS cuadrados, COUNT(*) FILTER (WHERE status <> 'matched') AS diferencias,"
            ." COUNT(*) FILTER (WHERE status <> 'matched' AND resolved_at IS NULL) AS pendientes"
        )->first();

        return ['id' => $id, 'cuadrados' => (int) $r->cuadrados, 'diferencias' => (int) $r->diferencias, 'pendientes' => (int) $r->pendientes];
    }

    // Resolver en «Cobros sin pedido» cierra también la diferencia del cuadre que lo encontró.
    public static function resolverPorElPago(int $pagoId, int $porQuien, string $nota): void
    {
        $cuadres = DB::table('reconciliation_items')->where('payment_id', $pagoId)
            ->where('status', '<>', 'matched')->whereNull('resolved_at')->pluck('reconciliation_id');

        DB::table('reconciliation_items')->where('payment_id', $pagoId)->where('status', '<>', 'matched')->whereNull('resolved_at')
            ->update(['resolved_by' => $porQuien, 'resolved_at' => now(), 'resolution_note' => mb_substr($nota, 0, 500)]);

        $cuadres->unique()->each(fn ($id) => self::cerrarSiCuadra((int) $id));
    }

    public static function resolverRenglon(int $renglonId, int $porQuien, string $nota): void
    {
        $renglon = DB::table('reconciliation_items')->where('id', $renglonId)->lockForUpdate()->first();

        if ($renglon !== null && $renglon->status !== 'matched' && $renglon->resolved_at === null) {
            DB::table('reconciliation_items')->where('id', $renglonId)
                ->update(['resolved_by' => $porQuien, 'resolved_at' => now(), 'resolution_note' => mb_substr($nota, 0, 500)]);
            self::cerrarSiCuadra((int) $renglon->reconciliation_id);
        }
    }

    // Sin diferencias por revisar el día queda cerrado; una nueva lo vuelve a abrir.
    private static function cerrarSiCuadra(int $id): void
    {
        $pendientes = self::resumen($id)['pendientes'];
        DB::table('reconciliations')->where('id', $id)->update($pendientes === 0
            ? ['status' => 'closed', 'closed_at' => DB::raw('COALESCE(closed_at, now())')]
            : ['status' => 'review', 'closed_at' => null]);
    }

    // Los intentos de Bold abiertos ese día; los creados al asignar un cobro no existen en Bold.
    /** @return list<object> */
    private function cobrosDelDia(string $fecha): array
    {
        return DB::table('payment_intents as i')
            ->leftJoin('payments as p', 'p.payment_intent_id', '=', 'i.id')
            ->leftJoin('unmatched_capture_resolutions as r', 'r.payment_intent_id', '=', 'i.id')
            ->where('i.provider', self::PROVEEDOR)
            ->whereRaw('(i.created_at AT TIME ZONE ?)::date = ?', [self::ZONA, $fecha])
            ->whereRaw("(i.payload->>'asignado_de') IS NULL")
            // El rescate de un datáfono no existe en Bold: su pago se cuadra con la referencia original.
            ->whereRaw("(i.payload->>'rescatado_de') IS NULL")
            ->leftJoin('payment_intents as ri', fn ($j) => $j->whereRaw("ri.payload->>'rescatado_de' = i.id::text"))
            ->leftJoin('payments as rp', 'rp.payment_intent_id', '=', 'ri.id')
            ->orderBy('i.id')
            ->get(['i.id', 'i.provider_reference', 'i.amount as monto_intento', 'r.action as resuelto',
                DB::raw('COALESCE(rp.id, p.id) as pago_id'), DB::raw('COALESCE(rp.status, p.status) as estado_pago'),
                DB::raw('COALESCE(rp.amount, p.amount) as monto_pago')])
            ->all();
    }

    /** @return list<object> */
    private function devolucionesDelDia(string $fecha): array
    {
        return DB::table('payment_refunds as d')
            ->join('payments as p', 'p.id', '=', 'd.payment_id')
            ->join('payment_intents as i', 'i.id', '=', 'p.payment_intent_id')
            ->where('p.provider', self::PROVEEDOR)
            ->whereNotNull('d.provider_refund_id')
            ->where('d.provider_refund_id', 'not like', DevolucionDelPedido::PREFIJO_MANUAL.'%')
            ->where('d.provider_refund_id', 'not like', RegistroDeLaDevolucion::POR_LA_TIENDA.'%')
            ->whereRaw('(COALESCE(d.confirmed_at, d.created_at) AT TIME ZONE ?)::date = ?', [self::ZONA, $fecha])
            ->orderBy('d.id')
            ->get(['d.id', 'd.amount', 'd.status', 'd.provider_refund_id', 'p.provider_payment_id', 'i.provider_reference'])
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function renglonDelCobro(object $c): ?array
    {
        $bold = $this->preguntar(fn () => CobroConDatafono::esDelDatafono((string) $c->provider_reference)
            ? $this->delDatafono((string) $c->provider_reference)
            : $this->bold->checkPayment($c->provider_reference));
        $base = ['payment_id' => $c->pago_id, 'expected_amount' => $c->estado_pago === 'succeeded' ? $c->monto_pago : null];

        if ($bold === null) {
            return $base + ['kind' => 'provider_error', 'status' => 'unmatched', 'notes' => 'Bold no contestó la consulta.'];
        }

        $estado = strtoupper((string) ($bold['status'] ?? ''));
        $monto = $bold['amount']['total_amount'] ?? ($bold['amount']['total'] ?? null);
        $real = is_numeric($monto) ? round((float) $monto, 2) : null;
        $nuestro = $base['expected_amount'] !== null ? round((float) $base['expected_amount'], 2) : null;

        if ($estado === 'APPROVED') {
            if ($nuestro !== null) {
                return $real !== null && $real !== $nuestro
                    ? $base + ['actual_amount' => $real, 'kind' => 'amount_mismatch', 'status' => 'difference', 'notes' => 'Bold cobró otro monto.']
                    : $base + ['actual_amount' => $nuestro, 'kind' => 'matched', 'status' => 'matched'];
            }

            $real ??= round((float) $c->monto_intento, 2);

            if ($c->resuelto !== null) {
                return ['payment_id' => $c->pago_id, 'expected_amount' => $real, 'actual_amount' => $real, 'kind' => 'matched',
                    'status' => 'matched', 'notes' => 'Cobro sin pedido '.CobroSinPedido::ACCIONES[$c->resuelto].'.'];
            }

            // Cerrado aquí y cobrado en Bold: sale en «Cobros sin pedido» para resolverlo.
            if ($c->pago_id !== null && in_array($c->estado_pago, ['failed', 'cancelled'], true)) {
                ConfirmacionDePago::marcarSinCapturar((int) $c->id, $bold, 'lo encontró el cuadre con Bold');
            }

            return $base + ['actual_amount' => $real, 'kind' => 'missing_in_ours', 'status' => 'difference',
                'notes' => 'Bold lo cobró y aquí no quedó cobrado.'];
        }

        $devuelto = $estado === 'VOIDED' && ($c->resuelto === 'refund' || DB::table('payment_refunds')
            ->where('payment_id', $c->pago_id)->where('status', 'succeeded')->exists());

        if ($nuestro === null || $devuelto) {
            // Nadie cobró (rechazo, vencido) o se anuló de los dos lados: no hay plata que cuadrar.
            return $devuelto ? $base + ['expected_amount' => $nuestro ?? $real ?? round((float) $c->monto_intento, 2),
                'actual_amount' => $nuestro ?? $real ?? round((float) $c->monto_intento, 2), 'kind' => 'matched', 'status' => 'matched',
                'notes' => 'Anulado en Bold.'] : null;
        }

        return $base + ['actual_amount' => null, 'kind' => 'missing_in_provider', 'status' => 'difference',
            'notes' => "Aquí quedó cobrado y Bold dice {$estado}."];
    }

    /** @return array<string, mixed> */
    private function renglonDeLaDevolucion(object $d): array
    {
        $anulacion = str_starts_with((string) $d->provider_refund_id, PaymentRefund::PREFIJO_ANULACION);
        $bold = $this->preguntar(fn () => $anulacion
            ? $this->bold->checkPayment($d->provider_reference)
            : $this->bold->estadoDeDevolucion((string) $d->provider_payment_id));
        $base = ['refund_id' => $d->id, 'expected_amount' => $d->amount];

        if ($bold === null) {
            return $base + ['kind' => 'provider_error', 'status' => 'unmatched', 'notes' => 'Bold no contestó la consulta de la devolución.'];
        }

        $estado = strtoupper((string) ($bold['status'] ?? ''));
        $hechaEnBold = $anulacion ? $estado === 'VOIDED' : $estado === 'APPROVED';
        $hechaAqui = $d->status === 'succeeded';

        return match (true) {
            $hechaEnBold === $hechaAqui => $base + ['actual_amount' => $d->amount, 'kind' => 'matched', 'status' => 'matched'],
            $hechaAqui => $base + ['actual_amount' => null, 'kind' => 'missing_in_provider', 'status' => 'difference',
                'notes' => "Aquí la devolución está hecha y Bold dice {$estado}."],
            default => $base + ['actual_amount' => $d->amount, 'kind' => 'missing_in_ours', 'status' => 'difference',
                'notes' => 'Bold ya devolvió y aquí sigue sin cerrar.'],
        };
    }

    // El datáfono va por otra API de Bold: sus avisos dicen si cobró, como la consulta en línea.
    /** @return array<string, mixed> */
    private function delDatafono(string $referencia): array
    {
        $final = collect($this->datafono->consultar($referencia))
            ->first(fn (array $a) => in_array($a['type'] ?? null, ['SALE_APPROVED', 'SALE_REJECTED'], true));

        if ($final === null) {
            return ['status' => 'NOT_FOUND'];
        }

        return ['status' => $final['type'] === 'SALE_APPROVED' ? 'APPROVED' : 'REJECTED',
            'amount' => ['total_amount' => $final['data']['amount']['total'] ?? null]];
    }

    // `null` si Bold no contestó; un 404 es una respuesta: Bold no conoce ese cobro.
    /** @return array<string, mixed>|null */
    private function preguntar(\Closure $consulta): ?array
    {
        try {
            return $consulta();
        } catch (FalloDeLaPasarela $e) {
            return $e->estado() === 404 ? ['status' => 'NOT_FOUND'] : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    // Repetir el cuadre del mismo día actualiza cada renglón y conserva quién lo resolvió.
    /** @param array<string, mixed>|null $renglon */
    private function guardar(int $cuadre, string $referencia, ?array $renglon): void
    {
        if ($renglon === null) {
            return;
        }

        $fila = $renglon + ['payment_id' => null, 'refund_id' => null, 'expected_amount' => null, 'actual_amount' => null, 'notes' => null];
        DB::table('reconciliation_items')->upsert(
            [['reconciliation_id' => $cuadre, 'external_reference' => $referencia] + $fila],
            ['reconciliation_id', 'external_reference'],
            array_keys($fila),
        );
    }
}
