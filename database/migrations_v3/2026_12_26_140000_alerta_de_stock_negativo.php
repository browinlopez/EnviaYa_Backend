<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// «En negativo» se avisa una vez, como lo bajo y lo que vence, hasta que se corrija.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.inventory_alerts_sent DROP CONSTRAINT IF EXISTS ck_inventory_alerts_sent_kind;
            ALTER TABLE app.inventory_alerts_sent ADD CONSTRAINT ck_inventory_alerts_sent_kind
                CHECK (kind IN ('bajo', 'vence', 'negativo'));
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DELETE FROM app.inventory_alerts_sent WHERE kind = 'negativo';
            ALTER TABLE app.inventory_alerts_sent DROP CONSTRAINT IF EXISTS ck_inventory_alerts_sent_kind;
            ALTER TABLE app.inventory_alerts_sent ADD CONSTRAINT ck_inventory_alerts_sent_kind CHECK (kind IN ('bajo', 'vence'));
            SQL);
    }
};
