<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;

// Los guardas miran «hoy» (vigencia, cupo, vínculo): se abren para cargar y `Cierre` los repone.
final class Preparacion implements Paso
{
    public const CUPO_DE_PASO = 9999999999.99;

    public function nombre(): string
    {
        return 'preparacion';
    }

    public function ejecutar(Contexto $c): int
    {
        // Vigente y sin tope mientras se cargan sus descuentos; `Cierre` le devuelve fechas, estado y tope.
        $n = $c->insertar('promotions', array_map(fn ($p) => [
            'id' => $p['promotion_id'], 'business_id' => $p['busines_id'], 'promotion_code' => $p['code_promotions'],
            'description' => $p['description'], 'type' => Transformaciones::TIPOS_DE_PROMOCION[$p['tipo']] ?? 'none',
            'percentage_discount' => Transformaciones::porcentaje($p['percentage_discount']),
            'buy_quantity' => $p['lleva'], 'pay_quantity' => $p['paga'], 'start_date' => null, 'end_date' => null,
            'max_uses' => null, 'sent_at' => $c->fecha($p['sent_at']), 'recipients_count' => (int) $p['recipients_count'],
            'created_by' => $p['created_by'], 'status' => 1,
            'created_at' => $c->fecha($p['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($p['updated_at']) ?? $c->momento(),
        ], $c->filas('promotions')));

        $n += $c->insertar('promotion_products', array_map(fn ($pp) => [
            'id' => $pp['id'], 'promotion_id' => $pp['promotion_id'], 'product_id' => $pp['products_id'],
        ], $c->filas('promotion_products')));

        // El cupo de hoy puede ser menor que la deuda que hubo; se carga abierto y se restaura al final.
        $n += $c->insertar('store_credits', array_map(fn ($s) => [
            'id' => $s['id'], 'business_id' => $s['busines_id'], 'user_id' => $s['user_id'],
            'credit_limit' => self::CUPO_DE_PASO, 'created_by' => $s['created_by'],
            'created_at' => $c->fecha($s['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($s['updated_at']) ?? $c->momento(),
        ], $c->filas('store_credits')));

        // El trigger pide vínculo activo al asignar; el que ya se quitó se reactiva solo durante la carga.
        $pares = [];
        foreach ($c->filas('orderssales') as $o) {
            if ($o['domiciliary_id'] !== null) {
                $pares[$o['busines_id'].'|'.$o['domiciliary_id']] = [(int) $o['busines_id'], (int) $o['domiciliary_id']];
            }
        }
        foreach ($pares as [$negocio, $domiciliario]) {
            $n += $c->db()->table('business_couriers')->insertOrIgnore([
                'business_id' => $negocio, 'courier_id' => $domiciliario, 'status' => 1,
            ]);
            $n += $c->db()->table('business_couriers')->where('business_id', $negocio)->where('courier_id', $domiciliario)
                ->where('status', '<>', 1)->update(['status' => 1]);
        }

        return $n;
    }
}
