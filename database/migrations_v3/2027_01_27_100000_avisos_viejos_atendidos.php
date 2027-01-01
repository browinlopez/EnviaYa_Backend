<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Los avisos de antes de AvisosAtendidos seguían «Pendientes» con su pedido ya entregado.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            -- Los mismos tipos de AvisosAtendidos::ANTES_DE_TERMINAR: el último paso espera a que se lea.
            UPDATE app.notifications n
               SET is_read = true, attended_at = now(),
                   attended_as = CASE s.status WHEN 'cancelled' THEN 'cancelado' ELSE 'entregado' END
              FROM app.sales s
             WHERE n.attended_at IS NULL AND n.is_read IS NOT TRUE
               AND n.type IN ('pedido_nuevo', 'pedido_para_tomar', 'pedido_soltado', 'pedido_aceptado',
                   'pedido_programado_pronto', 'pedido_programado_15', 'recordatorio_programado',
                   'recordatorio_programado_15', 'pedido_en_camino', 'pedido_listo_para_recoger',
                   'domiciliario_en_porteria', 'domiciliario_llego', 'entrega_asignada', 'pedido_devolviendo')
               AND s.id::text = n.data->>'order_id'
               AND s.status IN ('completed', 'cancelled');

            -- Los del chat se atienden al leerlo: quien ya leyó ese mensaje no tiene nada pendiente.
            UPDATE app.notifications n
               SET is_read = true, attended_at = now(), attended_as = 'leido'
              FROM app.chat_participants cp
             WHERE n.attended_at IS NULL AND n.is_read IS NOT TRUE
               AND n.type IN ('mensaje_nuevo', 'preorden_respondida')
               AND cp.chat_id::text = n.data->>'chat_id' AND cp.user_id = n.user_id
               AND n.data->>'message_id' ~ '^[0-9]{1,18}$'
               AND cp.last_read_message_id >= (n.data->>'message_id')::bigint;
        SQL);
    }

    // Solo datos: volver atrás no sabría cuáles se marcaron aquí y cuáles se leyeron de verdad.
    public function down(): void {}
};
