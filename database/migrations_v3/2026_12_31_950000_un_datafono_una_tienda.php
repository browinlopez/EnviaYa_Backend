<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// VeciPa'Ya asigna los datáfonos: quitar uno lo marca y el serial queda libre para otra tienda.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        $db->unprepared(<<<'SQL'
            ALTER TABLE app.bold_terminals ADD COLUMN IF NOT EXISTS deleted_at timestamptz;
            -- Un datáfono, una tienda: el serial se repite solo entre los ya quitados.
            ALTER TABLE app.bold_terminals DROP CONSTRAINT IF EXISTS uq_bold_terminals_serial;
            CREATE UNIQUE INDEX IF NOT EXISTS uq_bold_terminals_serial_activo
                ON app.bold_terminals (serial) WHERE deleted_at IS NULL;
            SQL);
        // Ya no se borra la fila: lo que se cobró con ese datáfono sigue diciendo cuál era.
        $db->unprepared('REVOKE DELETE ON app.bold_terminals FROM '.$this->rol().';');
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $db->unprepared('GRANT DELETE ON app.bold_terminals TO '.$this->rol().';');
        $db->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.uq_bold_terminals_serial_activo;
            ALTER TABLE app.bold_terminals ADD CONSTRAINT uq_bold_terminals_serial UNIQUE (serial);
            ALTER TABLE app.bold_terminals DROP COLUMN IF EXISTS deleted_at;
            SQL);
    }
};
