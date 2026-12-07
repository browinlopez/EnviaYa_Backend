<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Guardar reemplaza la semana: el UNIQUE no mira is_active y una fila apagada bloquea esa hora.
    public const CON_BORRADO = [
        'business_hour_intervals',
        'business_hour_exceptions',
    ];

    // Sin índices nuevos: los UNIQUE de las dos tablas ya cubren los prefijos que se consultan.
    public function up(): void
    {
        $this->cambiar('GRANT DELETE ON %s TO %s');
    }

    public function down(): void
    {
        $this->cambiar('REVOKE DELETE ON %s FROM %s');
    }

    private function cambiar(string $plantilla): void
    {
        $tablas = implode(', ', array_map(fn ($t) => 'app.'.$t, self::CON_BORRADO));

        DB::connection($this->getConnection())
            ->unprepared(sprintf($plantilla, $tablas, $this->rol()).';');
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }
};
