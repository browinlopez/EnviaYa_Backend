<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Lo que hizo cada administrador, en palabras del dueño y no como rutas.
class BitacoraDelNegocio
{
    // Del más específico al más general: gana la primera que coincide.
    private const ACCIONES = [
        ['POST', '#/ventas-mostrador/\{id\}/cancelar$#', 'venta_anulada'],
        ['POST', '#/ventas-mostrador/\{id\}/devolucion$#', 'venta_devuelta'],
        ['POST', '#/devoluciones/\{id\}/transferida$#', 'devolucion_transferida'],
        ['POST', '#/(ventas-mostrador|pedidos)/\{id\}/cambio$#', 'cambio_danado'],
        ['POST', '#/ventas-mostrador$#', 'venta_mostrador'],
        ['POST', '#/caja/cerrar$#', 'caja_cerrada'],
        ['PUT', '#/pedidos/\{id\}/cancelar$#', 'pedido_cancelado'],
        ['PUT', '#/pedidos/estado$#', 'pedido_estado'],
        ['PUT', '#/pedidos/pesaje$#', 'pedido_pesaje'],
        ['POST', '#/pedidos/\{id\}/devolucion$#', 'pedido_devolucion'],
        ['POST', '#/efectivo/\{id\}/entregas$#', 'efectivo_recibido'],
        ['POST', '#/entregas-al-dueno/\{id\}/resolver$#', 'entrega_resuelta'],
        ['POST', '#/entregas-al-dueno$#', 'entrega_al_dueno'],
        ['POST', '#/creditos/\{userId\}/abonos$#', 'abono_credito'],
        ['PUT', '#/productos/\{id\}$#', 'producto_editado'],
        ['POST', '#/productos#', 'producto_creado'],
        ['DELETE', '#/productos/\{id\}$#', 'producto_quitado'],
        ['POST', '#/inventario/conteos/\{id\}/aprobar$#', 'conteo_aprobado'],
        ['POST', '#/inventario/traslados/\{id\}/recibir$#', 'traslado_recibido'],
        ['PUT', '#/me/recibiendo$#', 'tienda_pausa'],
        ['PUT', '#/equipo/\{userId\}/permisos$#', 'permisos_administrador'],
        ['PUT', '#/datafonos/\{id\}/mostrador$#', 'datafono_mostrador'],
        ['PUT', '#/datafonos/\{id\}/domiciliarios$#', 'datafono_domiciliarios'],
        ['#', '#/horario#', 'horario'],
        ['#', '#/domiciliarios#', 'domiciliarios'],
        ['#', '#/clientes#', 'clientes'],
        ['POST', '#^/chats/send-message$#', 'mensaje'],
        ['#', '#/preorden#', 'preorden'],
    ];

    // Pedidos por POST que solo leen o calculan: no son cambios y llenaban la bitácora de ruido.
    public const RUTAS_DE_LECTURA = [
        '/v1/chats/messages',
        '/v1/chats/user-chats',
        '/v1/chats/updateMessage',
        '/v1/negocio/ventas-mostrador/cotizar',
    ];

    public const ETIQUETAS = [
        'venta_anulada' => 'Anuló una venta del Mostrador',
        'venta_mostrador' => 'Registró una venta en el Mostrador',
        'venta_devuelta' => 'Devolvió productos de una venta del Mostrador',
        'devolucion_transferida' => 'Marcó como transferida una devolución al cliente',
        'cambio_danado' => 'Cambió un producto dañado',
        'caja_cerrada' => 'Cerró la caja',
        'pedido_cancelado' => 'Canceló un pedido',
        'pedido_estado' => 'Cambió el estado de un pedido',
        'pedido_pesaje' => 'Ajustó el pesaje de un pedido',
        'pedido_devolucion' => 'Registró o recibió una devolución de un pedido',
        'efectivo_recibido' => 'Recibió efectivo de un domiciliario',
        'entrega_al_dueno' => 'Registró una entrega de efectivo al dueño',
        'entrega_resuelta' => 'Intentó confirmar o rechazar una entrega',
        'abono_credito' => 'Registró un abono a un crédito',
        'producto_editado' => 'Editó un producto',
        'producto_creado' => 'Agregó un producto',
        'producto_quitado' => 'Quitó un producto',
        'conteo_aprobado' => 'Aprobó un conteo de inventario',
        'traslado_recibido' => 'Recibió un traslado',
        'tienda_pausa' => 'Abrió o pausó la tienda',
        'datafono_mostrador' => 'Cambió el datáfono que se queda en el Mostrador',
        'datafono_domiciliarios' => 'Cambió a qué domiciliarios les da un datáfono',
        'horario' => 'Cambió el horario',
        'domiciliarios' => 'Cambió algo de los domiciliarios',
        'clientes' => 'Cambió algo de los clientes',
        'mensaje' => 'Respondió una conversación',
        'preorden' => 'Ajustó una preorden',
        'permisos_administrador' => 'Cambió lo que puede ver un administrador',
        'sin_permiso' => 'Intentó entrar a algo sin permiso',
        'otra' => 'Otro cambio',
    ];

    // Leer el chat o cotizar no se anota; si se lo negaron, sí, porque intentó algo sin permiso.
    public static function esLectura(string $plantilla, int $status): bool
    {
        return $status < 400 && in_array($plantilla, self::RUTAS_DE_LECTURA, true);
    }

    public static function accion(string $metodo, string $ruta, ?int $status = null): string
    {
        if ($status === 403 && self::accionSinEstado($metodo, $ruta) === 'otra') {
            return 'sin_permiso';
        }

        return self::accionSinEstado($metodo, $ruta);
    }

    private static function accionSinEstado(string $metodo, string $ruta): string
    {
        $ruta = preg_replace('#^/?(v1/)?(negocio/)?#', '/', $ruta) ?? $ruta;

        foreach (self::ACCIONES as [$m, $patron, $accion]) {
            if (($m === '#' || $m === $metodo) && preg_match($patron, $ruta)) {
                return $accion;
            }
        }

        return 'otra';
    }

    // Lo que hace el dueño no pasa por `anotar`, que es del administrador; esto sí se deja escrito.
    /** @param  array<string, mixed>  $detalle */
    public static function anotarDelDueno(Request $request, int $negocioId, array $detalle): void
    {
        $plantilla = '/'.ltrim((string) $request->route()?->uri(), '/');

        DB::table('business_staff_log')->insert([
            'business_id' => $negocioId,
            'user_id' => AdministradorDeLaTienda::quien($request)?->getKey(),
            'action' => self::accion($request->method(), $plantilla),
            'method' => $request->method(),
            'path' => mb_substr($plantilla, 0, 200),
            'status' => 200,
            'detail' => json_encode($detalle, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, total: int, pagina: int, por_pagina: int} */
    public static function de(int $negocioId, ?int $userId, int $pagina, int $porPagina): array
    {
        $base = DB::table('business_staff_log as l')
            ->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.business_id', $negocioId)
            ->when($userId, fn ($q) => $q->where('l.user_id', $userId))
            // Lo que se anotó antes de dejar de anotar lecturas tampoco se muestra.
            ->whereNot(fn ($q) => $q->where('l.action', 'otra')->where('l.status', '<', 400)
                ->whereIn('l.path', self::RUTAS_DE_LECTURA));

        $filas = (clone $base)->orderByDesc('l.created_at')->orderByDesc('l.id')
            ->forPage($pagina, $porPagina)
            ->get(['l.id', 'l.user_id', 'u.name as user_name', 'l.action', 'l.method', 'l.path', 'l.status', 'l.detail', 'l.created_at']);

        return [
            'data' => $filas->map(fn ($f) => self::fila($f))->all(),
            'total' => (clone $base)->count(),
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
        ];
    }

    /** @return array<string, mixed> */
    private static function fila(object $f): array
    {
        // Los «otro cambio» negados de antes se leen como lo que fueron: un intento sin permiso.
        $accion = $f->action === 'otra' && (int) $f->status === 403 ? 'sin_permiso' : $f->action;

        return [
            'id' => (int) $f->id,
            'user_id' => $f->user_id !== null ? (int) $f->user_id : null,
            'user_name' => $f->user_name,
            'action' => $accion,
            'label' => self::ETIQUETAS[$accion] ?? self::ETIQUETAS['otra'],
            // Un 4xx o 5xx es un intento que el servidor no dejó pasar: se muestra, pero distinto.
            'ok' => (int) $f->status < 400,
            'detail' => $f->detail ? json_decode((string) $f->detail, true) : null,
            'created_at' => $f->created_at,
        ];
    }
}
