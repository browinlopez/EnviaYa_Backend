<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // La bienvenida es un descuento válido sin cupón. Mismo nombre que en database/migrations.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sale_discounts DROP CONSTRAINT IF EXISTS ck_sale_discounts_origin;
            ALTER TABLE app.sale_discounts ADD CONSTRAINT ck_sale_discounts_origin CHECK (
                ((type = 'coupon') AND (coupon_id IS NOT NULL) AND (promotion_id IS NULL))
                OR ((type = 'promotion') AND (promotion_id IS NOT NULL) AND (coupon_id IS NULL))
                OR ((type = 'manual') AND (coupon_id IS NULL) AND (promotion_id IS NULL) AND (approved_by IS NOT NULL) AND (reason IS NOT NULL))
                OR ((type = 'welcome') AND (coupon_id IS NULL) AND (promotion_id IS NULL))
            );
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.sale_discounts DROP CONSTRAINT IF EXISTS ck_sale_discounts_origin;
            ALTER TABLE app.sale_discounts ADD CONSTRAINT ck_sale_discounts_origin CHECK (
                ((type = 'coupon') AND (coupon_id IS NOT NULL) AND (promotion_id IS NULL))
                OR ((type = 'promotion') AND (promotion_id IS NOT NULL) AND (coupon_id IS NULL))
                OR ((type = 'manual') AND (coupon_id IS NULL) AND (promotion_id IS NULL) AND (approved_by IS NOT NULL) AND (reason IS NOT NULL))
            );
            SQL);
    }
};
