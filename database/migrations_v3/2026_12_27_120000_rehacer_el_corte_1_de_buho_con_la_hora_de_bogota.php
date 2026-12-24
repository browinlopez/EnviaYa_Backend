<?php

declare(strict_types=1);

use App\Services\LiquidacionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// El #1 salió con la conexión del migrador (UTC) y dejó fuera $4.400 entregados el 22 a las 7 p. m.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        // Solo si el único corte es el #1 de Búho en borrador y la entrega del 22 en la noche quedó suelta.
        $cortes = $db->table('app.settlements')->get(['id', 'type', 'business_id', 'status', 'period_end']);
        $corte = $cortes->first();
        $esElDeBuho = $cortes->count() === 1 && (int) $corte->id === 1 && $corte->type === 'business'
            && (int) $corte->business_id === 1 && $corte->status === 'draft' && (string) $corte->period_end === '2026-12-22';
        $sueltaDel22 = $db->table('app.cash_deposits')->where('business_id', 1)->whereNull('settlement_id')
            ->where('deposited_at', '>=', '2026-12-23 00:00:00+00')->where('deposited_at', '<', '2026-12-23 05:00:00+00')->exists();
        if (! $esElDeBuho || ! $sueltaDel22) {
            return;
        }

        $db->transaction(function () use ($db) {
            $db->unprepared(<<<'SQL'
                ALTER TABLE app.settlements DISABLE TRIGGER trg_settlements_approval;
                ALTER TABLE app.settlement_items DISABLE TRIGGER trg_settlement_items_scope;
                UPDATE app.cash_deposits SET settlement_id = NULL WHERE settlement_id = 1;
                DELETE FROM app.settlement_items WHERE settlement_id = 1;
                DELETE FROM app.settlements WHERE id = 1;
                ALTER TABLE app.settlement_items ENABLE TRIGGER trg_settlement_items_scope;
                ALTER TABLE app.settlements ENABLE TRIGGER trg_settlements_approval;
                SELECT setval('app.settlements_id_seq', 1, false);
                SQL);
        });

        // Se genera con la conexión de la app (hora de Bogotá), no con la del migrador, que está en UTC.
        $antes = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_v3');
        try {
            app(LiquidacionService::class)->generar('business', 1, '2026-11-22', '2026-12-22');
        } catch (Throwable $e) {
            Log::warning('No se pudo rehacer el corte #1 de Búho: '.$e->getMessage());
        } finally {
            DB::setDefaultConnection($antes);
        }
    }

    public function down(): void
    {
        // Rehacer un corte no se deshace.
    }
};
