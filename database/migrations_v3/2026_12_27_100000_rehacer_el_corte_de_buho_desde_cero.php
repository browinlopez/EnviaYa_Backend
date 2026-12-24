<?php

declare(strict_types=1);

use App\Services\LiquidacionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Pedido del dueño (23-dic): borrar los cortes de prueba de Búho y dejar uno solo, el #1, desde cero.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        // Solo en producción y solo con esos tres cortes tal cual: en cualquier otra base no hace nada.
        $cortes = $db->table('app.settlements')->orderBy('id')->get(['id', 'type', 'business_id', 'courier_id', 'status']);
        $esperado = [[1, 'business', 1, 'cancelled'], [2, 'business', 1, 'draft'], [3, 'courier', null, 'cancelled']];
        $hallado = $cortes->map(fn ($c) => [(int) $c->id, $c->type, $c->business_id === null ? null : (int) $c->business_id, $c->status])->all();
        $esBuho = $db->table('app.businesses')->where('id', 1)->where('name', 'like', 'Mercadito B%ho')->exists();
        if ($hallado !== $esperado || ! $esBuho) {
            return;
        }

        $db->transaction(function () use ($db) {
            // El candado prohíbe borrar historia de cortes: se quita solo dentro de esta transacción.
            $db->unprepared(<<<'SQL'
                ALTER TABLE app.settlements DISABLE TRIGGER trg_settlements_approval;
                ALTER TABLE app.settlement_items DISABLE TRIGGER trg_settlement_items_scope;
                ALTER TABLE app.settlement_adjustments DISABLE TRIGGER trg_settlement_adjustments_guard;
                ALTER TABLE app.payouts DISABLE TRIGGER trg_payouts_limit;
                UPDATE app.cash_deposits SET settlement_id = NULL WHERE settlement_id IN (1, 2, 3);
                DELETE FROM app.payouts WHERE settlement_id IN (1, 2, 3);
                DELETE FROM app.settlement_adjustments WHERE settlement_id IN (1, 2, 3);
                DELETE FROM app.ledger_transactions WHERE settlement_id IN (1, 2, 3);
                DELETE FROM app.settlement_items WHERE settlement_id IN (1, 2, 3);
                DELETE FROM app.settlements WHERE id IN (1, 2, 3);
                ALTER TABLE app.payouts ENABLE TRIGGER trg_payouts_limit;
                ALTER TABLE app.settlement_adjustments ENABLE TRIGGER trg_settlement_adjustments_guard;
                ALTER TABLE app.settlement_items ENABLE TRIGGER trg_settlement_items_scope;
                ALTER TABLE app.settlements ENABLE TRIGGER trg_settlements_approval;
                SELECT setval('app.settlements_id_seq', 1, false);
                SQL);
        });

        // Si generar falla, el despliegue sigue: el corte se puede generar a mano desde el panel.
        try {
            app(LiquidacionService::class)->generar('business', 1, '2026-11-22', '2026-12-22');
        } catch (Throwable $e) {
            Log::warning('No se pudo generar el corte nuevo de Búho: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // Borrar cortes no se deshace: la historia ya no existe.
    }
};
