<?php

declare(strict_types=1);

use App\Services\LiquidacionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Genera el corte #1 de Búho, que quedó sin generar: fuera de transacción y con la hora de Bogotá.
return new class extends Migration
{
    // Dentro de la transacción del migrador, la conexión de la app no ve lo que este cambio deja listo.
    public $withinTransaction = false;

    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        // Solo si no queda ningún corte y el negocio 1 es Búho: en cualquier otra base no hace nada.
        $sinCortes = ! $db->table('app.settlements')->exists();
        $esBuho = $db->table('app.businesses')->where('id', 1)->where('name', 'like', 'Mercadito B%ho')->exists();
        if (! $sinCortes || ! $esBuho) {
            return;
        }

        $antes = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_v3');
        try {
            app(LiquidacionService::class)->generar('business', 1, '2026-11-22', '2026-12-22');
        } catch (Throwable $e) {
            Log::warning('No se pudo generar el corte #1 de Búho: '.$e->getMessage());
        } finally {
            DB::setDefaultConnection($antes);
        }
    }

    public function down(): void
    {
        // Generar un corte no se deshace aquí: se anula desde el panel.
    }
};
