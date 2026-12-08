<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\HistoriaDeVentas;
use App\Services\MigracionV3\Transformaciones;

// Saldo inicial del kardex = vendible de hoy + lo que la historia descontará y apartará.
final class Apertura implements Paso
{
    public function nombre(): string
    {
        return 'apertura';
    }

    public function ejecutar(Contexto $c): int
    {
        $historia = new HistoriaDeVentas($c);
        $mueve = $historia->movimientosPorOferta();
        $lotes = $c->db()->table('inventory_batches')->pluck('id', 'business_product_id')->all();
        $saldos = [];
        $aperturas = [];

        foreach ($c->filas('products_business') as $pb) {
            $id = (int) $pb['busines_products_id'];
            $hoy = Transformaciones::saldo($pb);
            $consumido = $mueve[$id]['consumido'] ?? 0.0;
            $apartado = $mueve[$id]['apartado'] ?? 0.0;
            $apertura = round($hoy + $consumido + $apartado, 3);

            if ($apertura <= 0 && $consumido == 0.0 && $apartado == 0.0) {
                continue;
            }

            $saldos[] = ['business_product_id' => $id, 'unit_code' => Transformaciones::unidad($pb['sale_unit'])['sale_unit']];

            if ($apertura < 0) {
                // Solo una venta deja el saldo negativo (ADR-005): lo que falta para llegar no se puede escribir.
                $c->hallazgo('products_business', $id, 'saldo_negativo_sin_historia', "faltan {$apertura} para llegar al saldo de hoy");
            }

            if ($apertura > 0) {
                $aperturas[] = [
                    'business_product_id' => $id, 'batch_id' => $lotes[$id] ?? null, 'movement_type' => 'opening',
                    'quantity_delta' => $apertura, 'unit_cost' => $pb['costo'] !== null ? Transformaciones::oferta($pb)['unit_cost'] : null,
                    'event_key' => "migracion:apertura:{$id}", 'notes' => 'Saldo de MySQL al migrar a la V3',
                    'created_at' => $c->fecha($pb['created_at']) ?? $c->momento(),
                ];
            }
        }

        return $c->insertar('inventory_stocks', $saldos) + $c->insertar('inventory_movements', $aperturas);
    }
}
