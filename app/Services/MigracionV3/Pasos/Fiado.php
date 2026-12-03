<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;

// Cargos y reversos ya entraron con su venta; aquí van los abonos y vuelve el cupo real.
final class Fiado implements Paso
{
    public function nombre(): string
    {
        return 'fiado';
    }

    public function ejecutar(Contexto $c): int
    {
        $abonos = collect($c->filas('store_credit_movements'))->where('type', 'abono')
            ->sortBy(fn ($m) => [$m['created_at'], $m['id']])->values();
        $n = 0;

        foreach ($abonos as $m) {
            if ((float) $m['amount'] >= 0 || $m['order_id'] !== null) {
                $c->hallazgo('store_credit_movements', $m['id'], 'abono_raro', 'abono positivo o atado a un pedido: no se pasa');

                continue;
            }
            $n += $c->insertar('store_credit_movements', [[
                'id' => $m['id'], 'store_credit_id' => $m['store_credit_id'], 'type' => 'repayment', 'amount' => $m['amount'],
                'notes' => $m['notes'], 'receipt_media_id' => $m['comprobante_media_id'], 'created_by' => $m['created_by'],
                'created_at' => $c->fecha($m['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($m['updated_at']) ?? $c->momento(),
            ]]);
        }

        $tipos = ['consumo', 'abono', 'reverso'];
        foreach (collect($c->filas('store_credit_movements'))->whereNotIn('type', $tipos) as $m) {
            $c->hallazgo('store_credit_movements', $m['id'], 'tipo_desconocido', 'no se pasa');
        }

        foreach ($c->filas('store_credits') as $s) {
            $n += $c->db()->table('store_credits')->where('id', $s['id'])->update(['credit_limit' => $s['credit_limit']]);
        }

        return $n;
    }
}
