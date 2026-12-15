<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Sin columna que diga el pedido, se ata solo cuando no hay otra opción: una reseña y un entregado.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            -- Tienda: el comprador tiene UNA reseña sin pedido en esa tienda y UN pedido entregado antes de ella.
            WITH resenas AS (
                SELECT r.id, r.buyer_id, r.business_id, r.created_at,
                       count(*) OVER (PARTITION BY r.buyer_id, r.business_id) AS sin_pedido
                FROM app.business_reviews r
                WHERE r.sale_id IS NULL AND r.buyer_id IS NOT NULL
            ), parejas AS (
                SELECT r.id AS review_id, min(s.id) AS sale_id
                FROM resenas r
                JOIN app.sales s ON s.buyer_id = r.buyer_id AND s.business_id = r.business_id
                    AND s.status = 'completed' AND s.completed_at <= r.created_at
                    AND NOT EXISTS (SELECT 1 FROM app.business_reviews b WHERE b.sale_id = s.id)
                WHERE r.sin_pedido = 1
                GROUP BY r.id
                HAVING count(*) = 1
            )
            UPDATE app.business_reviews r SET sale_id = p.sale_id FROM parejas p WHERE r.id = p.review_id;

            -- Domiciliario: lo mismo, con quien lo llevó (la última asignación que no se devolvió).
            WITH resenas AS (
                SELECT r.id, r.buyer_id, r.courier_id, r.created_at,
                       count(*) OVER (PARTITION BY r.buyer_id, r.courier_id) AS sin_pedido
                FROM app.courier_reviews r
                WHERE r.sale_id IS NULL AND r.buyer_id IS NOT NULL
            ), entregados AS (
                SELECT DISTINCT ON (a.sale_id) a.sale_id, a.courier_id, s.buyer_id, s.completed_at
                FROM app.delivery_assignments a
                JOIN app.sales s ON s.id = a.sale_id AND s.status = 'completed' AND s.buyer_id IS NOT NULL
                WHERE a.end_reason IS DISTINCT FROM 'returned_to_store'
                ORDER BY a.sale_id, a.id DESC
            ), parejas AS (
                SELECT r.id AS review_id, min(e.sale_id) AS sale_id
                FROM resenas r
                JOIN entregados e ON e.buyer_id = r.buyer_id AND e.courier_id = r.courier_id
                    AND e.completed_at <= r.created_at
                    AND NOT EXISTS (SELECT 1 FROM app.courier_reviews c WHERE c.sale_id = e.sale_id)
                WHERE r.sin_pedido = 1
                GROUP BY r.id
                HAVING count(*) = 1
            )
            UPDATE app.courier_reviews r SET sale_id = p.sale_id FROM parejas p WHERE r.id = p.review_id;
            SQL);
    }

    // No se sabe cuáles ató esta y cuáles la app: dejar el pedido puesto no rompe nada.
    public function down(): void {}
};
