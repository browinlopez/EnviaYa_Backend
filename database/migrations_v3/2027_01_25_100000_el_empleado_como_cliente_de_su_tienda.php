<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ADR-011: el empleado le compra a su tienda como cliente marcado, sin cambiar de rol.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_customers ADD COLUMN IF NOT EXISTS is_employee boolean NOT NULL DEFAULT false;
            ALTER TABLE app.sales ADD COLUMN IF NOT EXISTS is_employee_purchase boolean NOT NULL DEFAULT false;
            CREATE INDEX IF NOT EXISTS idx_business_customers_business_id_employees
                ON app.business_customers (business_id) WHERE is_employee;

            WITH empleados AS (
                SELECT m.user_id FROM app.business_memberships m
                    JOIN app.roles r ON r.id = m.role_id AND r.scope = 'business' AND r.name = 'manager'
                    WHERE m.is_active
                UNION
                SELECT c.user_id FROM app.business_couriers bc JOIN app.couriers c ON c.id = bc.courier_id
                    WHERE bc.status = 1
            )
            INSERT INTO app.buyers (user_id) SELECT user_id FROM empleados
                ON CONFLICT (user_id) DO NOTHING;

            WITH empleados AS (
                SELECT m.business_id, m.user_id FROM app.business_memberships m
                    JOIN app.roles r ON r.id = m.role_id AND r.scope = 'business' AND r.name = 'manager'
                    WHERE m.is_active
                UNION
                SELECT bc.business_id, c.user_id FROM app.business_couriers bc JOIN app.couriers c ON c.id = bc.courier_id
                    WHERE bc.status = 1
            )
            INSERT INTO app.business_customers (business_id, user_id, is_employee)
                SELECT business_id, user_id, true FROM empleados
                ON CONFLICT (business_id, user_id) DO UPDATE SET is_employee = true;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_business_customers_business_id_employees;
            ALTER TABLE app.sales DROP COLUMN IF EXISTS is_employee_purchase;
            ALTER TABLE app.business_customers DROP COLUMN IF EXISTS is_employee;
            SQL);
    }
};
