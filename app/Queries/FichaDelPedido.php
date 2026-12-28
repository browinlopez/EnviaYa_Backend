<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Payment\PaymentRefund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Lo que la ficha necesita para seguir el pedido de punta a punta: pago, historia, chat y avisos.
class FichaDelPedido
{
    // Los medios como los dice la gente; el 4 es PSE aunque la tabla diga «transferencia».
    private const MEDIOS = [
        1 => 'Efectivo',
        2 => 'Tarjeta o enlace de Bold',
        3 => 'Tarjeta débito',
        4 => 'PSE (transferencia por Bold)',
        5 => 'QR de Bold',
        6 => 'Nequi o Daviplata',
        7 => 'Fiado (crédito de la tienda)',
        8 => 'Datáfono',
        9 => 'Saldo a favor',
    ];

    private const EVENTOS = [
        'assigned' => 'Domiciliario asignado',
        'accepted' => 'El domiciliario lo aceptó',
        'picked_up' => 'Recogido en la tienda',
        'arrived' => 'Llegó a la puerta',
        'delivered' => 'Entregado',
        'failed' => 'No se pudo entregar',
        'cancelled' => 'Entrega cancelada',
        'returned_to_store' => 'Devuelto a la tienda',
    ];

    /** @return array<string, mixed> */
    public function de(int $id): array
    {
        $venta = DB::table('sales as s')->leftJoin('users as cu', 'cu.id', '=', 's.cancelled_by')
            ->leftJoin('users as au', 'au.id', '=', 's.accepted_by')
            ->where('s.id', $id)
            ->first(['s.id', 's.business_id', 's.buyer_id', 's.created_at', 's.accepted_at', 'au.name as accepted_by_name', 's.cancelled_at',
                's.cancellation_reason', 's.cancelled_by', 'cu.name as cancelled_by_name', 's.delivery_subsidy']);

        if ($venta === null) {
            return [];
        }

        $compradorUserId = DB::table('buyers')->where('id', $venta->buyer_id)->value('user_id');

        return [
            'pagos' => $this->pagos($id),
            'delivery_subsidy' => round((float) $venta->delivery_subsidy, 2),
            'cancelacion' => $venta->cancelled_at === null ? null : [
                'at' => $venta->cancelled_at,
                'motivo' => $venta->cancellation_reason,
                'por_id' => $venta->cancelled_by,
                'por' => $venta->cancelled_by_name,
            ],
            'historial' => $this->historial($venta),
            'chat_id' => $this->chat($id, (int) $venta->business_id, $compradorUserId ? (int) $compradorUserId : null),
            'avisos' => $this->avisos($id, $compradorUserId ? (int) $compradorUserId : null),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function pagos(int $id): array
    {
        $filas = DB::table('payments as p')->leftJoin('payment_methods as pm', 'pm.id', '=', 'p.payment_method_id')
            ->where('p.sale_id', $id)->orderBy('p.id')
            ->get(['p.id', 'p.payment_method_id', 'pm.name as method_name', 'p.provider', 'p.provider_payment_id',
                'p.amount', 'p.status', 'p.paid_at', 'p.gateway_fee', 'p.created_at']);

        $devoluciones = PaymentRefund::whereIn('payment_id', $filas->pluck('id'))->orderBy('id')->get()->groupBy('payment_id');

        return $filas->map(fn ($p) => [
            'id' => (int) $p->id,
            'methods_id' => $p->payment_method_id !== null ? (int) $p->payment_method_id : null,
            'medio' => self::MEDIOS[(int) $p->payment_method_id] ?? ($p->method_name ?: 'Sin medio'),
            'provider' => $p->provider,
            'provider_payment_id' => $p->provider_payment_id,
            'amount' => round((float) $p->amount, 2),
            'status' => $p->status,
            'paid_at' => $p->paid_at,
            'gateway_fee' => $p->gateway_fee !== null ? round((float) $p->gateway_fee, 2) : null,
            'created_at' => $p->created_at,
            'devoluciones' => ($devoluciones[$p->id] ?? collect())->map(fn (PaymentRefund $d) => [
                'id' => $d->id,
                'amount' => round((float) $d->amount, 2),
                'status' => $d->status,
                'estado' => $d->comoAntes((int) $p->payment_method_id),
                'reason' => $d->reason,
                'provider_refund_id' => $d->provider_refund_id,
                'created_at' => $d->created_at,
                'confirmed_at' => $d->confirmed_at,
            ])->values()->all(),
        ])->values()->all();
    }

    // Cada paso con su hora y su autor, de más viejo a más nuevo.
    /** @return list<array{at: string, que: string, por: ?string, nota: ?string}> */
    private function historial(object $venta): array
    {
        $pasos = [$this->paso($venta->created_at, 'Pedido creado')];

        if ($venta->accepted_at) {
            $pasos[] = $this->paso($venta->accepted_at, 'La tienda lo aceptó', $venta->accepted_by_name);
        }

        $lista = DB::table('sale_fulfillments')->where('sale_id', $venta->id)->value('ready_at');
        if ($lista) {
            $pasos[] = $this->paso($lista, 'Listo para salir');
        }

        $eventos = DB::table('delivery_events as e')
            ->join('delivery_assignments as a', 'a.id', '=', 'e.delivery_assignment_id')
            ->leftJoin('couriers as c', 'c.id', '=', 'a.courier_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'c.user_id')
            ->leftJoin('users as au', 'au.id', '=', 'e.actor_id')
            ->where('a.sale_id', $venta->id)->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.event_type', 'e.created_at', 'e.notes', 'a.end_reason', 'cu.name as courier', 'au.name as actor']);

        foreach ($eventos as $e) {
            // La reasignación reusa «devuelto a la tienda»; el motivo de cierre la distingue.
            $que = $e->event_type === 'returned_to_store' && $e->end_reason === 'reassigned'
                ? 'Le quitaron el pedido (reasignado)'
                : (self::EVENTOS[$e->event_type] ?? (string) $e->event_type);
            $pasos[] = $this->paso($e->created_at, $e->courier ? "{$que} · {$e->courier}" : $que, $e->actor, $e->notes);
        }

        $novedades = DB::table('delivery_issues as i')->leftJoin('users as hu', 'hu.id', '=', 'i.handled_by')
            ->where('i.sale_id', $venta->id)->orderBy('i.id')
            ->get(['i.reason', 'i.note', 'i.created_at', 'i.handled_at', 'i.handled_note', 'hu.name as handled_by']);

        foreach ($novedades as $n) {
            $pasos[] = $this->paso($n->created_at, "Novedad: {$n->reason}", null, $n->note);
            if ($n->handled_at) {
                $pasos[] = $this->paso($n->handled_at, 'Novedad gestionada', $n->handled_by, $n->handled_note);
            }
        }

        if ($venta->cancelled_at) {
            $pasos[] = $this->paso($venta->cancelled_at, 'Pedido cancelado', $venta->cancelled_by_name, $venta->cancellation_reason);
        }

        // usort es estable desde PHP 8: si dos pasos comparten hora, queda el orden en que se armaron.
        usort($pasos, fn (array $x, array $y) => Carbon::parse($x['at'])->getTimestamp() <=> Carbon::parse($y['at'])->getTimestamp());

        return $pasos;
    }

    // La base devuelve texto o nulo: el paso sale con la misma forma venga de donde venga.
    /** @return array{at: string, que: string, por: ?string, nota: ?string} */
    private function paso(mixed $at, string $que, mixed $por = null, mixed $nota = null): array
    {
        return [
            'at' => (string) $at,
            'que' => $que,
            'por' => is_string($por) ? $por : null,
            'nota' => is_string($nota) ? $nota : null,
        ];
    }

    // La preorden que lo originó; si no la hay, la conversación del cliente con esa tienda.
    private function chat(int $id, int $negocio, ?int $comprador): ?int
    {
        $deLaPreorden = DB::table('preorders')->where('sale_id', $id)->whereNotNull('chat_id')->orderByDesc('id')->value('chat_id');

        if ($deLaPreorden !== null || $comprador === null) {
            return $deLaPreorden !== null ? (int) $deLaPreorden : null;
        }

        $chat = DB::table('chats as c')
            ->join('chat_participants as cp', 'cp.chat_id', '=', 'c.id')
            ->where('c.business_id', $negocio)->where('cp.user_id', $comprador)
            ->orderByDesc('c.id')->value('c.id');

        return $chat !== null ? (int) $chat : null;
    }

    // Los avisos automáticos que `Avisos::para` guardó con este pedido en sus datos.
    /** @return list<array<string, mixed>> */
    private function avisos(int $id, ?int $comprador): array
    {
        $domiciliarios = DB::table('delivery_assignments as a')->join('couriers as c', 'c.id', '=', 'a.courier_id')
            ->where('a.sale_id', $id)->pluck('c.user_id')->map(fn ($v) => (int) $v)->all();

        return DB::table('notifications as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->where('n.data->order_id', (string) $id)
            ->orderBy('n.notified_at')->orderBy('n.id')
            ->get(['n.id', 'n.user_id', 'u.name', 'n.type', 'n.message', 'n.notified_at', 'n.is_read'])
            ->map(fn ($n) => [
                'id' => (int) $n->id,
                'para' => match (true) {
                    $comprador !== null && (int) $n->user_id === $comprador => 'cliente',
                    in_array((int) $n->user_id, $domiciliarios, true) => 'domiciliario',
                    default => 'tienda',
                },
                'nombre' => $n->name,
                'tipo' => $n->type,
                'mensaje' => $n->message,
                'at' => $n->notified_at,
                'leido' => (bool) $n->is_read,
            ])->values()->all();
    }
}
