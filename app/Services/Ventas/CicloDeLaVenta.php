<?php

declare(strict_types=1);

namespace App\Services\Ventas;

use App\Models\Domiciliary;
use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\EntregaDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Services\BilleteraDeDomicilios;
use App\Services\CobroContraEntrega;
use App\Services\Comercial\Captacion;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\ExistenciasDelPedido;
use App\Services\Logistica\PruebasDeEntrega;
use App\Services\PinDeEntrega;
use App\Services\ProgramaDeReferidos;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// ADR-005 §1: cada estado escribe venta y entrega a la vez, en el orden que piden los triggers.
class CicloDeLaVenta
{
    public function __construct(
        private readonly ExistenciasDelPedido $existencias,
        private readonly CobroContraEntrega $cobros,
        private readonly PruebasDeEntrega $pruebas,
        private readonly ProgramaDeReferidos $referidos,
        private readonly BilleteraDeDomicilios $billetera,
        private readonly SaldoAFavor $saldo,
    ) {}

    // 1 → 2. Si algo falta por pesar la venta sigue `pending`: sus líneas todavía cambian.
    public function aceptar(OrdersSales $venta, ?int $quien = null): void
    {
        if ($venta->accepted_at === null) {
            $venta->forceFill(['accepted_at' => now(), 'accepted_by' => $quien]);
        }

        if ($venta->weighing_state !== OrdersSales::POR_PESAR) {
            $this->confirmar($venta);

            return;
        }

        $venta->save();
    }

    public function confirmar(OrdersSales $venta): void
    {
        if ($venta->status === 'confirmed') {
            return;
        }

        $venta->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
    }

    public function marcarLista(OrdersSales $venta): void
    {
        $entrega = $this->entrega($venta);

        if ($entrega->status === 'pending') {
            $entrega->forceFill(['status' => 'ready', 'ready_at' => $entrega->ready_at ?? now()])->save();
        }
    }

    // 2 → 3. La entrega pasa por «lista» (los triggers no saltan de pendiente a despachada).
    public function despachar(OrdersSales $venta, Domiciliary $domiciliario, ?int $autor, ?int $minutos): void
    {
        $this->marcarLista($venta);
        $entrega = $this->entrega($venta);

        $asignacion = AsignacionDeEntrega::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'courier_id' => $domiciliario->id,
            'assigned_by' => $autor,
            'assigned_at' => now(),
        ]);
        $this->evento($asignacion, 'assigned', $autor);

        // Si lo toma él mismo de su lista, también lo aceptó; si se lo da la tienda, lo recibe en la mano.
        if ($autor !== null && $autor === (int) $domiciliario->user_id) {
            $this->evento($asignacion, 'accepted', $autor);
        }

        $this->evento($asignacion, 'picked_up', (int) $domiciliario->user_id);

        $entrega->forceFill([
            'status' => 'dispatched',
            'dispatched_at' => now(),
            'arrived_at' => null,
            'promised_minutes' => $minutos > 0 ? $minutos : null,
        ])->save();
        PinDeEntrega::emitir($entrega);
        $venta->unsetRelation('domiciliary');
    }

    // No marca «recogido» como `despachar`: el repartidor nuevo lo recoge desde su app como siempre.
    public function asignarDomiciliario(OrdersSales $venta, Domiciliary $nuevo, ?int $autor, ?int $minutos): void
    {
        if ($venta->pickup) {
            throw new RuntimeException('Este pedido lo recoge el cliente en el negocio: no lleva domiciliario.');
        }

        $entrega = $this->entrega($venta);

        // Entregado, cancelado o fallado ya no admiten repartidor.
        if (! in_array($entrega->status, ['pending', 'ready', 'dispatched', 'arrived'], true)) {
            throw new RuntimeException('Este pedido ya no admite domiciliario.');
        }

        // Reasignar o recolocar: se cierra la asignación que estuviera viva.
        $previa = $this->asignacionActiva($venta);

        if ($previa !== null) {
            if ((int) $previa->courier_id === (int) $nuevo->id) {
                throw new RuntimeException('El pedido ya está asignado a ese domiciliario.');
            }

            // Reusa `returned_to_store`; el motivo `reassigned` lo distingue de una devolución real.
            $this->evento($previa, AsignacionDeEntrega::DEVUELTO, $autor);
            $previa->forceFill(['ended_at' => now(), 'end_reason' => 'reassigned'])->save();
        }

        // Los triggers no saltan de pendiente a despachada: la entrega pasa por «lista».
        if ($entrega->status === 'pending') {
            $this->marcarLista($venta);
            $entrega->refresh();
        }

        $asignacion = AsignacionDeEntrega::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'courier_id' => $nuevo->id,
            'assigned_by' => $autor,
            'assigned_at' => now(),
        ]);
        $this->evento($asignacion, 'assigned', $autor);

        $entrega->forceFill([
            'status' => 'dispatched',
            'dispatched_at' => now(),
            'arrived_at' => null,
            'promised_minutes' => $minutos !== null && $minutos > 0 ? $minutos : null,
            'delivery_pin_hash' => null,
            'pin_attempts' => 0,
        ])->save();
        PinDeEntrega::emitir($entrega);
        $venta->unsetRelation('domiciliary');
    }

    public function llegar(OrdersSales $venta, ?int $autor): void
    {
        $entrega = $this->entrega($venta);

        if ($entrega->status !== 'dispatched') {
            return;
        }

        $entrega->forceFill(['status' => 'arrived', 'arrived_at' => now()])->save();
        $asignacion = $this->asignacionActiva($venta);

        if ($asignacion !== null) {
            $this->evento($asignacion, 'arrived', $autor);
        }
    }

    // 3 → 2 (ADR-007 §1): cierra la asignación con su motivo y la entrega vuelve a «lista» para otro.
    public function devolverALaTienda(OrdersSales $venta, ?int $autor, string $motivo): void
    {
        $entrega = $this->entrega($venta);
        $asignacion = $this->asignacionActiva($venta);

        if ($entrega->status !== 'dispatched' || $asignacion === null) {
            throw new RuntimeException('Ese pedido ya no está en camino.');
        }

        DB::table('delivery_events')->insert([
            'delivery_assignment_id' => $asignacion->id,
            'event_type' => AsignacionDeEntrega::DEVUELTO,
            'actor_id' => $autor,
            'notes' => mb_substr($motivo, 0, 500),
            'created_at' => now(),
        ]);
        $asignacion->forceFill(['ended_at' => now(), 'end_reason' => AsignacionDeEntrega::DEVUELTO])->save();

        // El PIN y los relojes eran de ese viaje: el siguiente los vuelve a poner al despachar.
        $entrega->forceFill([
            'status' => 'ready',
            'dispatched_at' => null,
            'arrived_at' => null,
            'promised_minutes' => null,
            'delivery_pin_hash' => null,
            'pin_attempts' => 0,
        ])->save();
        $venta->unsetRelation('domiciliary');
    }

    // 2/3 → 4: descuenta lo apartado, cobra, deja la prueba de entrega y cierra la venta.
    public function entregar(OrdersSales $venta, ?int $autor, ?float $pagaCon = null, string $prueba = 'manual'): void
    {
        $this->confirmar($venta);
        $entrega = $this->entrega($venta);
        $asignacion = $venta->pickup ? null : $this->asignacionActiva($venta);

        if (! $venta->pickup && $asignacion === null) {
            throw new RuntimeException('Este pedido no tiene domiciliario asignado.');
        }

        $this->existencias->consumir($venta, $autor);

        if ($asignacion !== null) {
            $entregado = $this->evento($asignacion, 'delivered', $autor);
            $this->pruebas->alEntregar($venta, $entregado, $prueba, $autor);
        }

        $this->cobros->registrar($venta, $asignacion?->courier_id, $autor, $pagaCon);

        if ($entrega->status === 'pending') {
            $this->marcarLista($venta);
            $entrega->refresh();
        }

        $entrega->forceFill(['status' => 'fulfilled', 'fulfilled_at' => now()])->save();
        $venta->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        $venta->unsetRelation('payments')->unsetRelation('pago');

        // Primera compra completada: si el comprador fue referido, su padrino cobra la meta (P14).
        $this->referidos->calificarPorVenta($venta);
        app(Captacion::class)->marcarPrimeraCompra($venta);
    }

    // 3 → 6: no se pudo entregar; el domiciliario lo lleva de vuelta.
    public function fallar(OrdersSales $venta, ?int $autor): void
    {
        $this->entrega($venta)->forceFill(['status' => 'failed'])->save();
        $asignacion = $this->asignacionActiva($venta);

        if ($asignacion !== null) {
            $this->evento($asignacion, 'failed', $autor);
        }
    }

    // → 5. Los triggers piden soltar lo apartado, anular el pago pendiente y cerrar la entrega antes.
    public function cancelar(OrdersSales $venta, ?int $autor, ?string $motivo = null): void
    {
        // Antes de cerrar la venta: la base no deja cancelarla con el saldo a favor aún gastado.
        $this->saldo->reversarUso($venta, $autor, trim((string) $motivo) ?: 'Pedido cancelado');
        $this->existencias->devolver($venta);
        $this->billetera->devolverDe((int) $venta->id);
        $this->billetera->revocarOtorgadosPor((int) $venta->id);

        DB::table('payments')->where('sale_id', $venta->id)->where('status', 'pending')
            ->update(['status' => 'cancelled']);
        DB::table('payment_transactions')->where('sale_id', $venta->id)->where('status', 'pending')
            ->update(['status' => 'cancelled']);
        DB::table('payment_intents')->where('sale_id', $venta->id)->whereIn('status', ['pending', 'active'])
            ->update(['status' => 'cancelled']);

        $entrega = $venta->entrega()->first();

        if ($entrega !== null && ! in_array($entrega->status, ['cancelled', 'failed', 'fulfilled'], true)) {
            $entrega->forceFill(['status' => 'cancelled'])->save();
        }

        $asignacion = $this->asignacionActiva($venta);

        if ($asignacion !== null) {
            $this->evento($asignacion, 'cancelled', $autor);
            $asignacion->forceFill(['ended_at' => now(), 'end_reason' => 'cancelled'])->save();
        }

        $motivo = trim((string) $motivo);
        $venta->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => $motivo !== '' ? mb_substr($motivo, 0, 500) : null,
            'cancelled_by' => $autor,
        ])->save();
        $venta->unsetRelation('entrega')->unsetRelation('pago');
    }

    private function entrega(OrdersSales $venta): EntregaDeLaVenta
    {
        $entrega = $venta->entrega;

        if ($entrega === null) {
            throw new RuntimeException('Esta venta no tiene entrega.');
        }

        return $entrega;
    }

    private function asignacionActiva(OrdersSales $venta): ?AsignacionDeEntrega
    {
        return AsignacionDeEntrega::where('sale_id', $venta->id)->whereNull('ended_at')->orderByDesc('id')->first();
    }

    private function evento(AsignacionDeEntrega $asignacion, string $tipo, ?int $autor): int
    {
        return (int) DB::table('delivery_events')->insertGetId([
            'delivery_assignment_id' => $asignacion->id,
            'event_type' => $tipo,
            'actor_id' => $autor,
            'created_at' => now(),
        ]);
    }
}
