<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EL TIPO 'welcome' PARA EL BONO DE BIENVENIDA (P4).
 *
 * El descuento de bienvenida lo pone la plataforma y no cuelga de ningún cupón
 * ni promoción. El CHECK de origen solo admitía coupon/promotion/manual, así
 * que se amplía para aceptar una fila 'welcome' sin cupón ni promoción. Nada
 * más cambia: el resto del constraint queda igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.sale_discounts DROP CONSTRAINT ck_sale_discounts_origin');
        DB::statement(
            "ALTER TABLE app.sale_discounts ADD CONSTRAINT ck_sale_discounts_origin CHECK (
                ((type = 'coupon') AND (coupon_id IS NOT NULL) AND (promotion_id IS NULL))
                OR ((type = 'promotion') AND (promotion_id IS NOT NULL) AND (coupon_id IS NULL))
                OR ((type = 'manual') AND (coupon_id IS NULL) AND (promotion_id IS NULL) AND (approved_by IS NOT NULL) AND (reason IS NOT NULL))
                OR ((type = 'welcome') AND (coupon_id IS NULL) AND (promotion_id IS NULL))
            )"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.sale_discounts DROP CONSTRAINT ck_sale_discounts_origin');
        DB::statement(
            "ALTER TABLE app.sale_discounts ADD CONSTRAINT ck_sale_discounts_origin CHECK (
                ((type = 'coupon') AND (coupon_id IS NOT NULL) AND (promotion_id IS NULL))
                OR ((type = 'promotion') AND (promotion_id IS NOT NULL) AND (coupon_id IS NULL))
                OR ((type = 'manual') AND (coupon_id IS NULL) AND (promotion_id IS NULL) AND (approved_by IS NOT NULL) AND (reason IS NOT NULL))
            )"
        );
    }
};
