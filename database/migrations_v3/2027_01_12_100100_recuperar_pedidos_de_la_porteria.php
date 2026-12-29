<?php

declare(strict_types=1);

use App\Services\Conjuntos\PedidosSinEntrada;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Los pedidos que el 409 «ya está adentro» dejó sin anotar vuelven a la entrada de ese viaje.
return new class extends Migration
{
    // En la transacción del migrador, la conexión de la app no vería la columna del cambio anterior.
    public $withinTransaction = false;

    public function up(): void
    {
        $antes = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_v3');
        try {
            Log::info('Pedidos unidos a su entrada en portería: '.app(PedidosSinEntrada::class)->recuperar().'.');
        } catch (Throwable $e) {
            Log::warning('No se pudieron recuperar los pedidos de la portería: '.$e->getMessage());
        } finally {
            DB::setDefaultConnection($antes);
        }
    }

    public function down(): void
    {
        // Los borra la migración de la marca, que es la que sabe cuáles son.
    }
};
