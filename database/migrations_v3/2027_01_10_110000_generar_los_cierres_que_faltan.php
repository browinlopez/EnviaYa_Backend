<?php

declare(strict_types=1);

use App\Services\Negocios\CierresQueFaltan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Los días pasados que vendieron sin cierre (Búho, del 22 al 27 de diciembre): se generan sin conteo y marcados.
return new class extends Migration
{
    // Dentro de la transacción del migrador, la conexión de la app no ve la columna que deja el cambio anterior.
    public $withinTransaction = false;

    public function up(): void
    {
        // La foto sale de CierreDelDia, que lee con la conexión de la app; el migrador solo pone el esquema.
        $antes = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_v3');
        try {
            $hecho = app(CierresQueFaltan::class)->generar();
            Log::info("Cierres generados sin conteo: {$hecho['generados']}; fallidos: {$hecho['fallidos']}.");
        } catch (Throwable $e) {
            Log::warning('No se pudieron generar los cierres que faltan: '.$e->getMessage());
        } finally {
            DB::setDefaultConnection($antes);
        }
    }

    public function down(): void
    {
        // Nada se borra: los cierres generados quedan marcados con `generated`.
    }
};
