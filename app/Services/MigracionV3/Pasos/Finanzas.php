<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;

/** Gastos del negocio, comprobantes, ajustes de la plataforma y la auditoría. */
final class Finanzas implements Paso
{
    public function nombre(): string
    {
        return 'finanzas';
    }

    public function ejecutar(Contexto $c): int
    {
        $n = $c->insertar('business_expenses', array_map(fn ($g) => [
            'id' => $g['gasto_id'], 'business_id' => $g['busines_id'], 'type' => Transformaciones::TIPOS_DE_GASTO[$g['tipo']] ?? 'other',
            'name' => $g['nombre'], 'amount' => $g['monto'], 'frequency' => Transformaciones::FRECUENCIAS[$g['frecuencia']] ?? 'monthly',
            'starts_at' => $g['desde'], 'ends_at' => $g['hasta'],
            'created_at' => $c->fecha($g['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($g['updated_at']) ?? $c->momento(),
        ], $c->filas('gastos_del_negocio')));

        $n += $c->insertar('monthly_expenses', array_map(fn ($m) => [
            'id' => $m['id'], 'expense_id' => $m['gasto_id'], 'period' => $m['periodo'], 'amount' => $m['monto'],
            'created_at' => $c->fecha($m['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($m['updated_at']) ?? $c->momento(),
        ], $c->filas('gastos_del_mes')));

        $n += $c->insertar('invoices', array_map(fn ($f) => [
            'id' => $f['invoice_id'], 'sale_id' => $f['orderSales_id'], 'business_id' => $f['busines_id'], 'buyer_id' => $f['buyer_id'],
            'payment_id' => $f['payments_id'], 'payment_provider' => $f['payment_provider'], 'payment_reference' => $f['payment_reference'],
            'invoice_number' => $f['invoice_number'], 'invoice_date' => $c->fecha($f['invoice_date']), 'subtotal' => $f['subtotal'],
            'discount' => $f['descuento'], 'delivery_fee' => $f['domicilio'], 'courier_fee' => $f['domiciliary_fee'], 'iva' => $f['iva'],
            'total' => $f['total'], 'currency' => $f['currency'] ?: 'COP', 'snapshot' => $f['snapshot'], 'status' => (int) $f['state'],
            'void_reason' => $f['void_reason'], 'voided_at' => $c->fecha($f['voided_at']), 'voided_by' => $f['voided_by'],
            'notes' => $f['notes'],
            'created_at' => $c->fecha($f['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($f['updated_at']) ?? $c->momento(),
        ], $c->filas('invoices')));

        $n += $c->insertar('platform_settings', array_map(fn ($s) => [
            'id' => $s['id'], 'key' => $s['key'], 'value' => $s['value'], 'updated_by' => $s['updated_by'],
            'created_at' => $c->fecha($s['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($s['updated_at']) ?? $c->momento(),
        ], $c->filas('platform_settings')));

        return $n + $this->auditoria($c);
    }

    // `audit.sanitize_audit` limpia claves sensibles y la URL al insertar, igual que con la app.
    private function auditoria(Contexto $c): int
    {
        $filas = [];
        foreach ($c->filas('audits') as $a) {
            $filas[] = [
                'id' => $a['id'], 'user_type' => $a['user_type'], 'user_id' => $a['user_id'], 'event' => $a['event'],
                'auditable_type' => $a['auditable_type'], 'auditable_id' => $a['auditable_id'],
                'old_values' => $this->json($c, $a['old_values'], (int) $a['id']), 'new_values' => $this->json($c, $a['new_values'], (int) $a['id']),
                'url' => null, 'ip_address' => filter_var($a['ip_address'], FILTER_VALIDATE_IP) !== false ? $a['ip_address'] : null,
                'user_agent' => $a['user_agent'], 'tags' => $a['tags'],
                'created_at' => $c->fecha($a['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($a['updated_at']) ?? $c->momento(),
            ];
        }

        foreach (array_chunk($filas, 500) as $lote) {
            $c->db()->table('audit.audits')->insert($lote);
        }

        return count($filas);
    }

    private function json(Contexto $c, mixed $texto, int $id): ?string
    {
        if ($texto === null || $texto === '') {
            return null;
        }
        if (json_decode((string) $texto) === null && json_last_error() !== JSON_ERROR_NONE) {
            $c->hallazgo('audits', $id, 'json_invalido', 'valores de la auditoría que no son JSON: quedan nulos');

            return null;
        }

        return (string) $texto;
    }
}
