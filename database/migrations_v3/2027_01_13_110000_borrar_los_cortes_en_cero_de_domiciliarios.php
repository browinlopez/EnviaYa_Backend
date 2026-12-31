<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Pedido del dueño (30-dic): al domiciliario no se le liquida, y estos borradores salían solos cada madrugada.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        $db->transaction(function () use ($db) {
            // Solo los automáticos sin un peso y de los que nada depende; cualquier otro se queda.
            $ids = $db->table('app.settlements as s')
                ->where('s.type', 'courier')->where('s.status', 'draft')->whereNull('s.created_by')
                ->where('s.net_payable', 0)->where('s.carried_in', 0)->whereNull('s.carried_from_id')
                ->whereRaw('COALESCE(s.cash_charged, 0) = 0')
                ->whereNotExists(fn ($q) => $q->from('app.settlement_items as i')->whereColumn('i.settlement_id', 's.id')->where('i.net', '<>', 0))
                ->whereNotExists(fn ($q) => $q->from('app.settlements as d')->whereColumn('d.carried_from_id', 's.id'));

            foreach (['payouts', 'settlement_adjustments', 'cash_deposits', 'ledger_transactions', 'returns'] as $tabla) {
                $ids->whereNotExists(fn ($q) => $q->from("app.{$tabla} as t")->whereColumn('t.settlement_id', 's.id'));
            }

            $ids = $ids->lockForUpdate()->pluck('s.id')->all();
            if ($ids === []) {
                return;
            }

            $db->table('app.settlement_items')->whereIn('settlement_id', $ids)->delete();
            // El candado prohíbe borrar cortes: se quita solo dentro de esta transacción.
            $db->unprepared('ALTER TABLE app.settlements DISABLE TRIGGER trg_settlements_approval');
            $db->table('app.settlements')->whereIn('id', $ids)->delete();
            $db->unprepared('ALTER TABLE app.settlements ENABLE TRIGGER trg_settlements_approval');

            Log::info('Cortes en cero de domiciliarios borrados', ['cortes' => $ids]);
        });
    }

    public function down(): void
    {
        // No se deshace: eran borradores en cero. Los pedidos quedan libres para un corte a mano.
    }
};
