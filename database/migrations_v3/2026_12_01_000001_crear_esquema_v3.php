<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // El archivo trae su propio BEGIN/COMMIT: envolverlo en otra transacción la cerraría antes.
    public $withinTransaction = false;

    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(
            (string) file_get_contents(database_path('v3/schema_full.sql'))
        );
    }

    public function down(): void
    {
        // La línea base no se deshace por partes: se recrea la base con scripts/v3-local.ps1.
        throw new RuntimeException('La línea base V3 no se revierte; recrea la base local.');
    }
};
