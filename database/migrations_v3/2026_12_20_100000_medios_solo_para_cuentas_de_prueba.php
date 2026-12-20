<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Quitar una cuenta de la lista es borrar su fila.
    public const CON_BORRADO = ['payment_test_accounts'];

    // Un medio nuevo se prueba con plata real en unas pocas cuentas antes de abrirlo a todos.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.payment_methods
                ADD COLUMN IF NOT EXISTS only_testers boolean NOT NULL DEFAULT false;
            CREATE TABLE IF NOT EXISTS app.payment_test_accounts (
                user_id    bigint      PRIMARY KEY REFERENCES app.users(id) ON DELETE CASCADE,
                added_by   bigint      REFERENCES app.users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX IF NOT EXISTS ix_payment_test_accounts_added_by ON app.payment_test_accounts (added_by);
            SQL);
        DB::connection($this->getConnection())->unprepared('GRANT DELETE ON app.payment_test_accounts TO '.$this->rol().';');
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS app.payment_test_accounts;
            ALTER TABLE app.payment_methods DROP COLUMN IF EXISTS only_testers;
            SQL);
    }
};
