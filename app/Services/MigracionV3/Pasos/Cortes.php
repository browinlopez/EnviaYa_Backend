<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\HistoriaDeVentas;

// ADR-009 §2: el corte nace en borrador con sus renglones, se aprueba y lo pagado va como giro.
final class Cortes implements Paso
{
    public function nombre(): string
    {
        return 'cortes';
    }

    public function ejecutar(Contexto $c): int
    {
        $desfase = (new HistoriaDeVentas($c))->desfaseDelMostrador();
        $renglones = collect($c->filas('settlement_items'))->groupBy('settlement_id');
        $qr = collect($c->filas('ventas_mostrador'))->whereNotNull('settlement_id')->groupBy('settlement_id');
        $n = 0;

        foreach (collect($c->filas('settlements'))->sortBy('id') as $s) {
            $tipo = $s['type'] === 'domiciliary' ? 'courier' : 'business';
            $estado = (int) $s['state'];
            // ADR-009 hecho 5: lo entregado en el mostrador viaja restando dentro del arrastre.
            $arrastre = round((float) $s['carried_in'] - ($tipo === 'business' ? (float) $s['counter_cash'] : 0.0), 2);
            // El efectivo que cobra el corte nuevo del domiciliario también viaja restando en el arrastre.
            $arrastre = round($arrastre - (float) ($s['cash_charged'] ?? 0), 2);

            $n += $c->insertar('settlements', [[
                'id' => $s['id'], 'type' => $tipo, 'business_id' => $tipo === 'business' ? $s['business_id'] : null,
                'courier_id' => $tipo === 'courier' ? $s['domiciliary_id'] : null, 'period_start' => $s['period_start'],
                'period_end' => $s['period_end'], 'gross' => $s['gross'], 'delivery_fees' => $s['delivery_fees'],
                'discounts' => $s['discounts'], 'platform_fee' => $s['platform_fee'], 'credit_sales' => $s['credit_sales'],
                'carried_in' => $arrastre, 'carried_from_id' => $s['carried_from_id'], 'net_payable' => $s['net_payable'],
                'status' => 'draft', 'notes' => $s['notes'], 'created_by' => $s['created_by'],
                'cash_balance' => $s['cash_balance'] ?? null, 'cash_charged' => $s['cash_charged'] ?? null,
                'created_at' => $c->fecha($s['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($s['updated_at']) ?? $c->momento(),
            ]]);

            // ADR-009 hecho 4: anular un corte suelta sus ventas; sus renglones no se pasan.
            if ($estado === 3) {
                $c->hallazgo('settlements', $s['id'], 'corte_anulado', ($renglones[$s['id']] ?? collect())->count().' renglones no se pasan');
                $c->db()->table('settlements')->where('id', $s['id'])->update(['status' => 'cancelled']);

                continue;
            }

            $filas = ($renglones[$s['id']] ?? collect())->map(fn ($i) => [
                'id' => $i['id'], 'settlement_id' => $s['id'], 'sale_id' => $i['order_id'], 'settlement_type' => $tipo,
                'gross' => $i['gross'], 'delivery_fee' => $i['delivery_fee'], 'discount' => $i['discount'],
                'credit' => $i['credit'], 'net' => $i['net'],
            ])->values()->all();
            // ADR-009 hecho 6: el QR del mostrador entra como renglón con su neto (total − comisión).
            foreach ($qr[$s['id']] ?? [] as $v) {
                $neto = round((float) $v['total'] - (float) $v['comision_pasarela'], 2);
                $filas[] = [
                    'settlement_id' => $s['id'], 'sale_id' => $desfase + (int) $v['venta_id'], 'settlement_type' => $tipo,
                    'gross' => $v['total'], 'net' => $neto,
                ];
            }
            foreach ($filas as $f) {
                $n += $c->insertar('settlement_items', [$f]);
            }

            if ($estado >= 1) {
                $n += $this->aprobar($c, $s);
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $s */
    private function aprobar(Contexto $c, array $s): int
    {
        $aprobado = $c->fecha($s['approved_at']) ?? $c->fecha($s['updated_at']) ?? $c->momento();
        $c->db()->table('settlements')->where('id', $s['id'])->update(['status' => 'approved', 'approved_at' => $aprobado]);

        if ((int) $s['state'] !== 2 || (float) $s['net_payable'] <= 0) {
            return 1;
        }

        // El pago dentro del corte de antes es un giro: transferencia salvo que la referencia diga Nequi.
        $referencia = $s['payment_reference'];

        return 1 + $c->insertar('payouts', [[
            'settlement_id' => $s['id'], 'amount' => $s['net_payable'], 'status' => 'paid',
            'provider' => is_string($referencia) && stripos($referencia, 'nequi') !== false ? 'nequi' : 'bank_transfer',
            'provider_reference' => $referencia, 'idempotency_key' => "migracion:corte:{$s['id']}",
            'created_at' => $c->fecha($s['paid_at']) ?? $aprobado, 'paid_at' => $c->fecha($s['paid_at']) ?? $aprobado,
        ]]);
    }
}
