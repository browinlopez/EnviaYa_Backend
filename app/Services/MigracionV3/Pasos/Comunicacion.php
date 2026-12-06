<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Console\Commands\AnonimizarVisitantes;
use App\Queries\LibroDeLaPorteria;
use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;
use App\Services\MigracionV3\UnidadesDelConjunto;

/** Chats y preórdenes, avisos, PQRS, fallos de la app y el libro de la portería. */
final class Comunicacion implements Paso
{
    // ADR-008 §3 y §2: lo que las tareas nocturnas borrarían o anonimizarían ya no se copia en claro.
    public const DIAS_DEL_AVISO_LEIDO = 90;

    public const DIAS_DEL_VISITANTE = 365;

    public function nombre(): string
    {
        return 'comunicacion';
    }

    public function ejecutar(Contexto $c): int
    {
        $roles = $c->db()->table('roles')->get()->keyBy(fn ($r) => $r->scope.'|'.$r->name)->map(fn ($r) => (int) $r->id)->all();
        $rol = fn (int $numero) => $roles[implode('|', Transformaciones::ROLES[$numero] ?? Transformaciones::ROLES[1])];

        $n = $c->insertar('chats', array_map(fn ($ch) => [
            'id' => $ch['chat_id'], 'type' => $ch['type'], 'business_id' => $ch['busines_id'], 'created_at' => $c->fecha($ch['created_at']),
        ], $c->filas('chats')));
        $n += $c->insertar('messages', array_map(fn ($m) => [
            'id' => $m['message_id'], 'chat_id' => $m['chat_id'], 'user_id' => $m['user_id'], 'role_id' => $rol((int) $m['role_id']),
            'content' => $m['content'], 'created_at' => $c->fecha($m['created_at']),
        ], $c->filas('messages')));
        $n += $c->insertar('chat_participants', array_map(fn ($p) => [
            'id' => $p['participant_id'], 'chat_id' => $p['chat_id'], 'user_id' => $p['user_id'], 'role_id' => $rol((int) $p['role_id']),
            'joined_at' => $c->fecha($p['joined_at']), 'last_read_message_id' => $p['last_read_message_id'],
        ], $c->filas('chat_participants')));

        return $n + $this->preordenes($c) + $this->avisos($c) + $this->soporte($c) + $this->porteria($c);
    }

    // ADR-005 hecho 5: la tabla manda en estado, líneas y total; la tarjeta del mensaje se conserva.
    private function preordenes(Contexto $c): int
    {
        $productos = $c->porClave('products', 'products_id');
        $preordenes = [];
        $lineas = [];

        foreach ($c->filas('preorders') as $p) {
            $estado = Transformaciones::estadoDeLaPreorden((string) $p['status'], $p['order_id'] !== null);
            $preordenes[] = [
                'id' => $p['id'], 'chat_id' => $p['chat_id'], 'message_id' => $p['message_id'], 'business_id' => $p['busines_id'],
                'buyer_user_id' => $p['buyer_user_id'], 'created_by' => $p['created_by'], 'origin' => $p['de'],
                'status' => $estado['status'], 'is_adjusted' => (bool) $p['ajustada'],
                'sale_id' => $estado['sale'] ? $p['order_id'] : null,
                'confirmed_at' => $estado['confirmada'] ? ($c->fecha($p['confirmed_at']) ?? $c->fecha($p['paid_at']) ?? $c->fecha($p['updated_at'])) : null,
                'cancelled_at' => $estado['status'] === 'cancelled' ? ($c->fecha($p['cancelled_at']) ?? $c->fecha($p['updated_at'])) : null,
                'created_at' => $c->fecha($p['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($p['updated_at']) ?? $c->momento(),
            ];
            if ((string) $p['status'] === 'paid' && $p['order_id'] === null) {
                $c->hallazgo('preorders', $p['id'], 'pagada_sin_pedido', 'queda pendiente confirmada (la V3 pide la venta)');
            }
            foreach (Transformaciones::lineasDeLaPreorden($p['items']) as $l) {
                $lineas[] = [
                    'preorder_id' => $p['id'], 'product_id' => isset($productos[$l['product_id']]) ? $l['product_id'] : null,
                    'product_name' => $l['name'], 'quantity' => $l['quantity'], 'unit_price' => $l['price'],
                    'requested_by_unit' => $l['requested_by_unit'], 'agreed_amount' => $l['agreed_amount'],
                ];
            }
        }

        return $c->insertar('preorders', $preordenes) + $c->insertar('preorder_items', $lineas)
            + $c->insertar('preorder_events', array_map(fn ($e) => [
                'id' => $e['id'], 'preorder_id' => $e['preorder_id'], 'user_id' => $e['user_id'], 'action' => $e['accion'],
                'before_data' => $e['antes'], 'after_data' => $e['despues'], 'created_at' => $c->fecha($e['created_at']),
            ], $c->filas('preorder_events')));
    }

    private function avisos(Contexto $c): int
    {
        $corte = $c->ahora->subDays(self::DIAS_DEL_AVISO_LEIDO)->utc()->format('Y-m-d H:i:sP');
        $filas = [];
        $podados = 0;
        foreach ($c->filas('notifications') as $a) {
            $hora = $c->fecha($a['date']);
            if ($a['read'] && $hora !== null && $hora < $corte) {
                $podados++;

                continue;
            }
            $filas[] = [
                'id' => $a['notification_id'], 'user_id' => $a['user_id'], 'type' => $a['tipo'], 'message' => $a['message'],
                'data' => $a['datos'], 'is_read' => $a['read'] === null ? null : (bool) $a['read'], 'notified_at' => $hora,
                'status' => (int) $a['state'],
            ];
        }
        if ($podados > 0) {
            $c->hallazgo('notifications', null, 'retencion', "{$podados} avisos leídos de más de ".self::DIAS_DEL_AVISO_LEIDO.' días no se pasan');
        }

        return $c->insertar('notifications', $filas);
    }

    private function soporte(Contexto $c): int
    {
        $n = $c->insertar('support_requests', array_map(fn ($q) => [
            'id' => $q['id'], 'code' => $q['code'], 'type' => Transformaciones::PQRS_TIPOS[$q['type']] ?? 'request',
            'channel' => Transformaciones::PQRS_CANALES[$q['channel']] ?? 'app',
            'priority' => Transformaciones::PQRS_PRIORIDADES[$q['priority']] ?? 'medium', 'user_id' => $q['user_id'],
            'sale_id' => $q['order_id'], 'business_id' => $q['business_id'], 'courier_id' => $q['domiciliary_id'],
            'contact_name' => $q['contact_name'], 'contact_email' => $q['contact_email'], 'contact_phone' => $q['contact_phone'],
            'subject' => $q['subject'], 'description' => $q['description'], 'status' => (int) $q['state'],
            'assigned_to' => $q['assigned_to'], 'due_at' => $c->fecha($q['due_at']), 'resolved_at' => $c->fecha($q['resolved_at']),
            'resolution' => $q['resolution'],
            'created_at' => $c->fecha($q['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($q['updated_at']) ?? $c->momento(),
        ], $c->filas('pqrs')));

        return $n + $c->insertar('client_errors', array_map(fn ($e) => [
            'id' => $e['id'], 'user_id' => $e['user_id'], 'platform' => $e['platform'], 'app_version' => $e['app_version'],
            'screen' => $e['pantalla'], 'message' => $e['mensaje'], 'stack_trace' => $e['traza'],
            'created_at' => $c->fecha($e['created_at']) ?? $c->momento(),
        ], $c->filas('client_errors')));
    }

    // ADR-008 §4: los pedidos de la entrada van a `complex_entry_sales`; el visitante busca su unidad.
    private function porteria(Contexto $c): int
    {
        $unidades = new UnidadesDelConjunto($c);
        $corte = $c->ahora->subDays(self::DIAS_DEL_VISITANTE)->utc()->format('Y-m-d H:i:sP');
        $pedidos = $c->porClave('orderssales', 'orderSales_id');
        $entradas = [];
        $ventas = [];
        $anonimas = 0;

        foreach ($c->filas('complex_entries') as $e) {
            $hora = $c->fecha($e['created_at']) ?? $c->momento();
            $fila = [
                'id' => $e['id'], 'complex_id' => $e['complex_id'], 'kind' => LibroDeLaPorteria::CLASES[$e['kind']] ?? 'visitor',
                'courier_id' => $e['domiciliary_id'], 'method' => LibroDeLaPorteria::METODOS[$e['method']] ?? 'manual',
                'visitor_name' => $e['visitor_name'], 'visitor_document' => $e['visitor_document'],
                'visitor_phone' => $e['visitor_phone'], 'visitor_company' => $e['visitor_company'],
                'vehicle_plate' => $e['vehicle_plate'], 'authorized_by' => $e['authorized_by'], 'notes' => $e['notes'],
                'exited_at' => $c->fecha($e['exited_at']), 'exit_registered_by' => $e['exit_registered_by'],
                'registered_by' => $e['registered_by'], 'created_at' => $hora, 'updated_at' => $c->fecha($e['updated_at']) ?? $hora,
                'complex_unit_id' => $e['domiciliary_id'] === null && $e['tower'] !== null
                    ? $unidades->buscarOCrear((int) $e['complex_id'], $e['tower'], $e['apartment']) : null,
            ];
            if ($hora < $corte) {
                $fila = [...$fila, ...array_fill_keys(AnonimizarVisitantes::DATOS_DE_LA_ENTRADA, null)];
                $anonimas++;
            }
            $entradas[] = $fila;

            foreach (Transformaciones::pedidosDeLaEntrada($e['orders']) as $pedido) {
                if (isset($pedidos[$pedido])) {
                    $ventas[] = ['complex_entry_id' => $e['id'], 'sale_id' => $pedido];
                } else {
                    $c->hallazgo('complex_entries', $e['id'], 'pedido_inexistente', "el JSON cita el pedido {$pedido}, que no existe");
                }
            }
        }
        if ($anonimas > 0) {
            $c->hallazgo('complex_entries', null, 'retencion', "{$anonimas} entradas de más de un año pasan anonimizadas");
        }

        return $c->insertar('complex_entries', $entradas) + $c->insertar('complex_entry_sales', $ventas) + $unidades->creadas();
    }
}
