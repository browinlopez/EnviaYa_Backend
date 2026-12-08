<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // La migración de datos deja su rastro aparte de `app`: el runtime no lo ve ni lo necesita.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS migracion;
            REVOKE ALL ON SCHEMA migracion FROM PUBLIC;

            CREATE TABLE migracion.steps (
                name text NOT NULL,
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                row_count bigint NOT NULL DEFAULT 0,
                details jsonb,
                CONSTRAINT pk_steps PRIMARY KEY (name),
                CONSTRAINT ck_steps_finished_after_start CHECK (finished_at >= started_at),
                CONSTRAINT ck_steps_row_count_nonnegative CHECK (row_count >= 0)
            );

            CREATE TABLE migracion.id_map (
                entity text NOT NULL,
                source_table text NOT NULL,
                source_id bigint NOT NULL,
                target_id bigint NOT NULL,
                CONSTRAINT pk_id_map PRIMARY KEY (entity, source_table, source_id),
                CONSTRAINT uq_id_map_entity_target_id UNIQUE (entity, target_id)
            );

            CREATE TABLE migracion.findings (
                id bigint GENERATED ALWAYS AS IDENTITY,
                step text NOT NULL,
                entity text NOT NULL,
                source_id bigint,
                kind text NOT NULL,
                decision text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT pk_findings PRIMARY KEY (id),
                CONSTRAINT ck_findings_kind_not_blank CHECK (btrim(kind) <> '')
            );
            CREATE INDEX idx_findings_step_kind ON migracion.findings (step, kind);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS migracion.findings;
            DROP TABLE IF EXISTS migracion.id_map;
            DROP TABLE IF EXISTS migracion.steps;
            DROP SCHEMA IF EXISTS migracion;
            SQL);
    }
};
