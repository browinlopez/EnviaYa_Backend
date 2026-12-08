<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;

/** GPS dentro de su plazo, reseñas, incidentes, depósitos del efectivo y sus apuntes. */
final class Logistica implements Paso
{
    // ADR-007 §2: lo que `ubicaciones:podar` borraría la primera noche no se copia.
    public const DIAS_DEL_GPS = 90;

    public function nombre(): string
    {
        return 'logistica';
    }

    public function ejecutar(Contexto $c): int
    {
        $corte = $c->ahora->subDays(self::DIAS_DEL_GPS)->utc()->format('Y-m-d H:i:sP');
        $posiciones = [];
        $viejas = 0;
        foreach ($c->filas('order_geolocation') as $g) {
            $hora = $c->fecha($g['created_at']) ?? $c->momento();
            if ($hora < $corte) {
                $viejas++;

                continue;
            }
            $posiciones[] = [
                'id' => $g['geolocation_id'], 'courier_id' => $g['domiciliary_id'], 'sale_id' => $g['orderSales_id'],
                'latitude' => $g['latitude'], 'longitude' => $g['longitude'], 'status' => (int) $g['state'],
                'created_at' => $hora, 'updated_at' => $c->fecha($g['updated_at']) ?? $hora,
            ];
        }
        if ($viejas > 0) {
            $c->hallazgo('order_geolocation', null, 'retencion', "{$viejas} posiciones de más de ".self::DIAS_DEL_GPS.' días no se pasan');
        }

        $n = $c->insertar('courier_location_history', $posiciones);
        $n += $c->insertar('courier_reviews', array_map(fn ($r) => [
            'id' => $r['reviews_id'], 'courier_id' => $r['domiciliary_id'], 'buyer_id' => $r['buyer_id'],
            'qualification' => $r['qualification'], 'comment' => $r['comment'], 'status' => (int) $r['state'],
            'created_at' => $c->fecha($r['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($r['updated_at']) ?? $c->momento(),
        ], $c->filas('domiciliary_reviews')));

        $n += $c->insertar('safety_incidents', array_map(fn ($s) => [
            'id' => $s['id'], 'courier_id' => $s['domiciliary_id'], 'sale_id' => $s['order_id'], 'business_id' => $s['business_id'],
            'occurred_at' => $c->fecha($s['occurred_at']), 'type' => Transformaciones::TIPOS_DE_INCIDENTE[$s['type']] ?? 'other',
            'severity' => Transformaciones::GRAVEDADES[$s['severity']] ?? 'minor', 'had_injuries' => (bool) $s['had_injuries'],
            'days_off' => (int) $s['days_off'], 'location' => $s['location'], 'latitude' => $s['latitude'],
            'longitude' => $s['longitude'], 'description' => $s['description'], 'actions' => $s['actions'],
            'status' => (int) $s['state'], 'closed_at' => $c->fecha($s['closed_at']), 'reported_by' => $s['reported_by'],
            'created_at' => $c->fecha($s['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($s['updated_at']) ?? $c->momento(),
        ], $c->filas('safety_incidents')));

        return $n + $this->efectivo($c);
    }

    // ADR-007 hecho 7: el depósito confirmado va primero; su apunte `deposit` lo exige el trigger.
    private function efectivo(Contexto $c): int
    {
        $n = $c->insertar('cash_deposits', array_map(fn ($d) => [
            'id' => $d['id'], 'courier_id' => $d['domiciliary_id'],
            'channel' => Transformaciones::CANALES_DEL_DEPOSITO[$d['canal']] ?? 'bank_deposit', 'business_id' => $d['busines_id'],
            'settlement_id' => $d['settlement_id'], 'amount' => $d['amount'], 'reference' => $d['reference'],
            'idempotency_key' => $d['idempotency_key'], 'deposited_at' => $c->fecha($d['deposited_at']),
            'receipt_path' => $d['receipt_path'], 'status' => Transformaciones::ESTADOS_DEL_DEPOSITO[$d['state']] ?? 'pending',
            'confirmed_by' => $d['confirmed_by'], 'confirmed_at' => $c->fecha($d['confirmed_at']), 'notes' => $d['notes'],
            'created_at' => $c->fecha($d['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($d['updated_at']) ?? $c->momento(),
        ], $c->filas('cash_deposits')));

        $apuntes = [];
        foreach ($c->filas('cash_movements') as $m) {
            $tipo = Transformaciones::MOVIMIENTOS_DE_EFECTIVO[$m['type']] ?? null;
            if ($tipo === 'collection') {
                continue;
            }
            if ($tipo === null) {
                $c->hallazgo('cash_movements', $m['id'], 'tipo_desconocido', 'no se pasa');

                continue;
            }
            $apuntes[] = [
                'id' => $m['id'], 'courier_id' => $m['domiciliary_id'], 'type' => $tipo, 'amount' => $m['amount'],
                'sale_id' => $tipo === 'adjustment' ? $m['order_id'] : null, 'deposit_id' => $tipo === 'deposit' ? $m['deposit_id'] : null,
                'notes' => $m['notes'], 'created_by' => $m['created_by'],
                'created_at' => $c->fecha($m['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($m['updated_at']) ?? $c->momento(),
            ];
        }

        return $n + $c->insertar('cash_movements', $apuntes);
    }
}
