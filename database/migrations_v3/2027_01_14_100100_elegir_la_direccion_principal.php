<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Quien ya estaba registrado queda con su principal; si hay duda, la app se lo pregunta.
return new class extends Migration
{
    public function up(): void
    {
        $bd = DB::connection($this->getConnection());

        // La que confirmó la administración manda; con varias, la última que confirmó.
        $confirmadas = $bd->affectingStatement(<<<'SQL'
            UPDATE app.user_addresses a SET is_primary = true
            FROM (
                SELECT DISTINCT ON (d.user_id) d.id
                FROM app.user_addresses d
                JOIN app.complex_unit_memberships m ON m.user_id = d.user_id AND m.complex_unit_id = d.complex_unit_id
                WHERE d.status = 1 AND m.ended_at IS NULL AND m.confirmation_status = 'confirmed'
                ORDER BY d.user_id, m.reviewed_at DESC NULLS LAST, m.id DESC, d.id DESC
            ) elegida
            WHERE a.id = elegida.id
              AND NOT EXISTS (SELECT 1 FROM app.user_addresses p WHERE p.user_id = a.user_id AND p.is_primary AND p.status = 1)
            SQL);

        // Sin confirmar solo se elige cuando no hay duda: una dirección, o varias al mismo apartamento.
        $unicas = $bd->affectingStatement(<<<'SQL'
            UPDATE app.user_addresses a SET is_primary = true
            FROM (
                SELECT max(d.id) AS id FROM app.user_addresses d WHERE d.status = 1
                GROUP BY d.user_id
                HAVING count(*) = 1 OR (count(DISTINCT d.complex_unit_id) = 1 AND count(d.complex_unit_id) = count(*))
            ) elegida
            WHERE a.id = elegida.id
              AND NOT EXISTS (SELECT 1 FROM app.user_addresses p WHERE p.user_id = a.user_id AND p.is_primary AND p.status = 1)
            SQL);

        $cerradas = $bd->affectingStatement(<<<'SQL'
            UPDATE app.complex_unit_memberships m SET ended_at = greatest(now(), m.started_at)
            WHERE m.ended_at IS NULL AND NOT EXISTS (
                SELECT 1 FROM app.user_addresses p
                WHERE p.user_id = m.user_id AND p.is_primary AND p.status = 1 AND p.complex_unit_id = m.complex_unit_id
            )
            SQL);

        Log::info("Dirección principal: {$confirmadas} por residencia confirmada, {$unicas} sin duda, {$cerradas} residencias cerradas.");
    }

    public function down(): void
    {
        // La marca se va con la columna; las residencias se abren al volver a guardar la dirección.
    }
};
