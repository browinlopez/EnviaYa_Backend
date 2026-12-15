<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Sin el pedido en la reseña, «Calificar» no se apagaba y el mismo pedido se calificaba otra vez.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_reviews
                ADD COLUMN sale_id bigint,
                ADD CONSTRAINT fk_business_reviews_sale_id FOREIGN KEY (sale_id)
                    REFERENCES app.sales (id) ON DELETE RESTRICT,
                ADD CONSTRAINT ck_business_reviews_sale_id_nonnegative CHECK (sale_id >= 0);
            ALTER TABLE app.courier_reviews
                ADD COLUMN sale_id bigint,
                ADD CONSTRAINT fk_courier_reviews_sale_id FOREIGN KEY (sale_id)
                    REFERENCES app.sales (id) ON DELETE RESTRICT,
                ADD CONSTRAINT ck_courier_reviews_sale_id_nonnegative CHECK (sale_id >= 0);

            -- Una reseña de la tienda y una del domiciliario por pedido: lo impone la base, no el controlador.
            CREATE UNIQUE INDEX uq_business_reviews_sale_id ON app.business_reviews (sale_id) WHERE sale_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_courier_reviews_sale_id ON app.courier_reviews (sale_id) WHERE sale_id IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.uq_courier_reviews_sale_id;
            DROP INDEX IF EXISTS app.uq_business_reviews_sale_id;
            ALTER TABLE app.courier_reviews
                DROP CONSTRAINT IF EXISTS ck_courier_reviews_sale_id_nonnegative,
                DROP CONSTRAINT IF EXISTS fk_courier_reviews_sale_id,
                DROP COLUMN IF EXISTS sale_id;
            ALTER TABLE app.business_reviews
                DROP CONSTRAINT IF EXISTS ck_business_reviews_sale_id_nonnegative,
                DROP CONSTRAINT IF EXISTS fk_business_reviews_sale_id,
                DROP COLUMN IF EXISTS sale_id;
            SQL);
    }
};
