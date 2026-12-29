<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Order\AsignacionDeEntrega;
use Illuminate\Support\Facades\DB;

// Entregados en el conjunto y sin anotar en la portería, aunque el domiciliario estaba adentro.
class PedidosSinEntrada
{
    // La salida se marca a veces antes de que el domiciliario toque «entregado».
    private const MARGEN = '10 minutes';

    // Sin entrada de ese domiciliario a esa hora no se inventa ninguna: el pedido se queda sin unir.
    public function recuperar(): int
    {
        return DB::affectingStatement(<<<'SQL'
            INSERT INTO complex_entry_sales (complex_entry_id, sale_id, recovered_at)
            SELECT DISTINCT ON (f.sale_id) x.id, f.sale_id, now()
            FROM sale_fulfillments f
            JOIN sale_addresses sa ON sa.sale_id = f.sale_id
            JOIN user_addresses ua ON ua.id = sa.user_address_id
            JOIN LATERAL (
                SELECT a.courier_id FROM delivery_assignments a
                WHERE a.sale_id = f.sale_id AND (a.end_reason IS NULL OR a.end_reason <> ?)
                ORDER BY a.id DESC LIMIT 1
            ) quien ON true
            JOIN complex_entries x ON x.complex_id = ua.complex_id AND x.courier_id = quien.courier_id
                AND x.kind = 'courier'
                AND x.created_at <= f.fulfilled_at
                AND (x.created_at AT TIME ZONE 'America/Bogota')::date = (f.fulfilled_at AT TIME ZONE 'America/Bogota')::date
                AND (x.exited_at IS NULL OR x.exited_at >= f.fulfilled_at - ?::interval)
            WHERE f.status = 'fulfilled' AND f.fulfilled_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM complex_entry_sales ya WHERE ya.sale_id = f.sale_id)
            ORDER BY f.sale_id, x.created_at DESC
            ON CONFLICT (complex_entry_id, sale_id) DO NOTHING
            SQL, [AsignacionDeEntrega::DEVUELTO, self::MARGEN]);
    }
}
