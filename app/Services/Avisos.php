<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\AvisoDeLaTienda;
use App\Events\AvisoPersonal;
use App\Jobs\EnviarAvisoPush;
use App\Models\Notification;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Services\Push\EntregaDelPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Crear un aviso personal y anunciarlo.
 *
 * Vive aparte para que dar un aviso sea una línea y no seis repetidas en cada
 * controlador. Sobre todo, para que guardar y anunciar vayan siempre juntos: si
 * cada sitio lo hiciera por su cuenta, tarde o temprano alguno guardaría sin
 * emitir —y el usuario vería el aviso solo al recargar— o emitiría sin guardar
 * —y el aviso desaparecería al cerrar la app—.
 *
 * TRES CAMINOS PARA EL MISMO AVISO, y cada uno cubre lo que el otro no:
 *
 *   · La FILA en la base es el que sobrevive. Se lee en la campana cuando sea.
 *   · El WEBSOCKET da la inmediatez, y solo con la app abierta y conectada.
 *   · El PUSH es el único que llega con la app CERRADA.
 *
 * Los tres salen de acá para que no vuelva a pasar lo que pasaba: los avisos de
 * pedido tenían los dos primeros y ninguno tenía el tercero, así que quien no
 * estuviera mirando la app en ese momento no se enteraba de que le habían
 * aceptado el pedido ni de que el domiciliario iba en camino.
 */
class Avisos
{
    /**
     * El título del push según el tipo de aviso.
     *
     * En la barra de notificaciones se compite con veinte aplicaciones y lo
     * único que se lee entero es el título. «VeciPa'Ya» no dice nada que no
     * diga ya el icono; «Tu pedido va en camino» se entiende sin abrir.
     */
    private const TITULOS = [
        'pedido_aceptado' => 'Pedido aceptado',
        'pedido_en_camino' => 'Tu pedido va en camino',
        'pedido_entregado' => 'Pedido entregado',
        'pedido_cancelado' => 'Pedido cancelado',
        'entrega_asignada' => 'Tienes una entrega',
        'entrega_reasignada' => 'Ya no llevas una entrega',
        'pedido_reasignado' => 'Cambió quien lleva tu pedido',
        'pedido_movido_por_la_central' => 'La central movió un pedido',
        'entrega_cerrada_por_la_central' => 'La central cerró una entrega',
        'pedido_nuevo' => '¡Pedido nuevo!',
        'mensaje_nuevo' => 'Mensaje nuevo',
        'pedido_para_tomar' => 'Pedido para tomar',
        'pedido_soltado' => 'Un domiciliario soltó un pedido',
        'pedido_devolviendo' => 'No se pudo entregar',
        'pedido_no_entregado' => 'No pudimos entregar tu pedido',
        'domiciliario_llego' => 'Tu pedido está en la puerta',
        'pedido_listo_para_recoger' => 'Ya puedes pasar por tu pedido',
        'pedido_programado_pronto' => 'Pedido programado',
        'pedido_programado_15' => 'Pedido programado en 15 minutos',
        'recordatorio_programado' => 'Tu pedido programado',
        'recordatorio_programado_15' => 'Tu pedido es en 15 minutos',
        'promocion' => 'Promoción nueva',
        'visita_por_autorizar' => '¿Dejas entrar a alguien?',
        'visita_llego' => 'Tu visita llegó',
        'vehiculo_sin_salir' => 'Un vehículo debe salir',
        'visita_respondida' => 'Ya contestaron en tu apartamento',
        'domiciliario_en_porteria' => 'Tu pedido ya entró al conjunto',
        'residencia_confirmada' => 'Ya puedes autorizar visitas',
        'residencia_rechazada' => 'No confirmaron tu residencia',
        'residente_por_confirmar' => 'Un vecino espera confirmación',
        'cupon_de_regreso' => 'Un regalo para tu próximo pedido',
        'comunicado_conjunto' => 'Comunicado de tu conjunto',
        'paquete_en_porteria' => 'Te llegó un paquete',
        'inventario_resumen' => 'Revisa tu inventario',
        'paquete_entregado' => 'Entregaron tu paquete',
        'reserva_confirmada' => 'Reserva confirmada',
        'reserva_cancelada' => 'Se canceló una reserva',
        'reserva_rechazada' => 'No aprobaron tu reserva',
        'reserva_por_aprobar' => 'Piden una zona común',
        'caso_del_conjunto' => 'Tu administración',
        'caso_por_responder' => 'Un vecino te escribió',
        'mudanza_confirmada' => 'Mudanza confirmada',
        'mudanza_rechazada' => 'No aprobaron la mudanza',
        'mudanza_cancelada' => 'Se canceló una mudanza',
        'mudanza_por_aprobar' => 'Piden una mudanza',
        'censo_por_revisar' => 'Un apartamento actualizó sus datos',
        'censo_revisado' => 'Revisaron los datos de tu apartamento',
        'censo_sobra' => 'Tu conjunto cambió los topes',
        'censo_por_corregir' => 'Corrige los datos de tu apartamento',
        'convivencia' => 'Tu administración',
        'convivencia_respondida' => 'Un apartamento respondió',
        'paquete_esperando' => 'Te espera un paquete',
        'reserva_proxima' => 'Tu reserva se acerca',
        'mudanza_proxima' => 'Tu mudanza se acerca',
        'caso_sin_responder' => 'Un vecino espera respuesta',
        'asamblea' => 'Asamblea de tu conjunto',
        'asamblea_proxima' => 'Se acerca la asamblea',
        'votacion_abierta' => 'Hay una votación abierta',
        'poder_por_aprobar' => 'Un vecino dio un poder',
        'coeficientes_cargados' => 'Tu archivo de coeficientes',
        'presupuesto_casi_agotado' => 'Presupuesto casi agotado',
        'pago_por_confirmar' => 'Un vecino envió un pago',
        'pago_de_administracion' => 'Tu pago de administración',
        'cuenta_de_pago_cambiada' => 'Cambió la cuenta de pago',
        'cuota_cobrada' => 'La cuota de tu conjunto',
        'cuota_por_vencer' => 'Se acerca la fecha de pago',
        'cartera_cargada' => 'Tu archivo de cartera',
        'cartera_actualizada' => 'Estado de cuenta actualizado',
        'pago_datafono_aprobado' => 'Pago recibido con datáfono',
        'pago_datafono_rechazado' => 'El datáfono rechazó el pago',
    ];

    /*
     * LO QUE EN LA VIDA DE UN PEDIDO PASA UNA SOLA VEZ.
     *
     * Un pedido se acepta, sale, llega y se entrega una vez. Si por cualquier
     * camino --un reintento, un estado que se corrige y se vuelve a poner--
     * el mismo aviso se pide dos veces para el mismo pedido y la misma
     * persona, la campana enseñaba cinco «Tu pedido fue entregado» iguales.
     * Para estos tipos, si ya existe, no se crea otro.
     *
     * Los demás SÍ pueden repetirse con razón: un pedido lo pueden soltar dos
     * domiciliarios distintos, y un chat trae muchos mensajes.
     */
    private const UNA_VEZ_POR_PEDIDO = [
        'pago_confirmado',
        'pago_datafono_aprobado',
        'domiciliario_en_porteria',
        'pedido_nuevo',
        'pedido_aceptado',
        'pedido_en_camino',
        'domiciliario_llego',
        'pedido_entregado',
        'pedido_cancelado',
        'pedido_no_entregado',
        'pedido_listo_para_recoger',
        'pedido_programado_pronto',
        'pedido_programado_15',
        'recordatorio_programado',
        'recordatorio_programado_15',
    ];

    // Lo que la tienda se avisa a sí misma; solo esto sale también por su canal del panel.
    public const TIPOS_DE_LA_TIENDA = [
        'pedido_nuevo', 'pedido_programado_pronto', 'pedido_programado_15', 'pedido_soltado',
        'pedido_devolviendo', 'pedido_movido_por_la_central', 'inventario_resumen', 'mensaje_nuevo',
    ];

    /** @var array{0: string, 1: float}|null El último aviso de tienda emitido, para no repetirlo por cada dueño. */
    private static ?array $ultimoDeLaTienda = null;

    /**
     * @param  array<string, mixed>  $datos  Contexto para que tocar el aviso
     *                                       lleve a alguna parte.
     * @param  bool  $push  A falso cuando quien llama ya manda el push por su
     *                      cuenta. Lo usa el envío de promociones, que va en
     *                      bloque a todos los afiliados de una vez en lugar de
     *                      uno por persona; sin esto, cada cliente recibiría la
     *                      misma promoción DOS veces.
     * @param  string|null  $titulo  Para cuando el título no depende del tipo
     *                               sino del contenido: en un chat es el NOMBRE de quien
     *                               escribe, que es lo que hace que se reconozca en la
     *                               barra sin abrir nada.
     */
    public static function para(
        int|string $userId,
        string $tipo,
        string $mensaje,
        array $datos = [],
        bool $push = true,
        ?string $titulo = null,
        array $entrega = [],
    ): ?Notification {
        $pedido = $datos['order_id'] ?? null;

        // Con el local en el aviso, la app se pasa a él antes de abrir el pedido.
        if ($pedido !== null && ! isset($datos['business_id'])) {
            $negocio = OrdersSales::withoutEagerLoads()->whereKey($pedido)->value('business_id');
            if ($negocio) {
                $datos['business_id'] = (int) $negocio;
            }
        }
        if ($pedido !== null && in_array($tipo, self::UNA_VEZ_POR_PEDIDO, true)) {
            $yaEsta = Notification::where('user_id', $userId)
                ->where('type', $tipo)
                ->where('data->order_id', (string) $pedido)
                ->first();
            if ($yaEsta) {
                return $yaEsta;
            }
        }

        try {
            // Con punto de guardado: en PostgreSQL un error suelto rompe la transacción del pedido.
            $aviso = self::delMismoChat((int) $userId, $tipo, $mensaje, $datos) ?? DB::transaction(fn () => Notification::create([
                'user_id' => $userId,
                'tipo' => $tipo,
                'message' => $mensaje,
                'datos' => $datos,
                'read' => false,
                'date' => now(),
                'state' => 1,
            ]));
        } catch (\Throwable $e) {
            // Si no se puede ni guardar, no hay aviso que dar. Se registra y se
            // sigue: ninguna operación debe caerse por no poder avisar.
            Log::warning('No se pudo guardar el aviso', [
                'user_id' => $userId,
                'tipo' => $tipo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $cuantos = (int) ($aviso->datos['cuantos'] ?? 1);
        if ($tipo === 'mensaje_nuevo' && $cuantos > 1) {
            $titulo = ($titulo ?? self::TITULOS[$tipo])." · {$cuantos} mensajes";
        }
        if (in_array($tipo, AvisosAtendidos::DEL_CHAT, true) && isset($datos['chat_id'])) {
            $entrega += ['etiqueta' => "chat-{$datos['chat_id']}"];
        } elseif (isset($datos['order_id'])) {
            // Una por pedido con su último paso: con esa etiqueta la app la quita cuando ya se atendió.
            $entrega += ['etiqueta' => "pedido-{$datos['order_id']}"];
        }

        /*
         * El anuncio va aparte y tolera el fallo: el aviso YA está guardado, así
         * que si Reverb está caído la persona lo verá igualmente al abrir su
         * campana. Perder la inmediatez es aceptable; perder el aviso no.
         */
        try {
            broadcast(new AvisoPersonal($aviso));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el aviso', [
                'notification_id' => $aviso->notification_id,
                'error' => $e->getMessage(),
            ]);
        }

        self::alPanelDeLaTienda($aviso, (int) $userId, $tipo, $datos);

        /*
         * Y al teléfono, aunque la app esté cerrada.
         *
         * Encolar tampoco puede tumbar la operación: si la cola no está
         * disponible, el pedido ya avanzó y el aviso sigue guardado. Se pierde
         * el timbre, no el aviso.
         */
        if ($push) {
            try {
                EnviarAvisoPush::dispatch(
                    $userId,
                    $titulo ?? self::TITULOS[$tipo] ?? "VeciPa'Ya",
                    $mensaje,
                    // El tipo viaja para que la app sepa a qué pantalla llevar
                    // al tocarla; sin él, el destino se perdería.
                    /*
                     * Y el ROL de quien lo recibe: «pedido cancelado» le llega
                     * al comprador, a la tienda y al domiciliario, y a cada
                     * uno lo lleva a una pantalla distinta. Con la app recién
                     * abierta desde la notificación, todavía no sabe quién
                     * entró.
                     */
                    ['tipo' => $tipo, 'rol' => (string) (User::find($userId)->rol ?? '')] + array_map(
                        fn ($v) => is_scalar($v) ? (string) $v : json_encode($v),
                        $datos,
                    ) + array_filter([
                        EntregaDelPush::ETIQUETA => $entrega['etiqueta'] ?? null,
                        EntregaDelPush::VENCE => $entrega['vence'] ?? null,
                    ]),
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo encolar el push del aviso', [
                    'notification_id' => $aviso->notification_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $aviso;
    }

    // Cinco mensajes seguidos son un solo aviso, con el último texto y la cuenta.
    /** @param array<string, mixed> $datos */
    private static function delMismoChat(int $userId, string $tipo, string $mensaje, array $datos): ?Notification
    {
        if ($tipo !== 'mensaje_nuevo' || empty($datos['chat_id'])) {
            return null;
        }

        return DB::transaction(function () use ($userId, $tipo, $mensaje, $datos) {
            $previo = Notification::where('user_id', $userId)->where('type', $tipo)->whereNull('attended_at')->whereRaw('is_read IS NOT TRUE')
                ->where('data->chat_id', (string) $datos['chat_id'])->orderByDesc('id')->lockForUpdate()->first();
            $previo?->update(['message' => $mensaje, 'date' => now(), 'datos' => [...$datos, 'cuantos' => (int) ($previo->datos['cuantos'] ?? 1) + 1]]);

            return $previo;
        });
    }

    /** @param array<string, mixed> $datos */
    private static function alPanelDeLaTienda(Notification $aviso, int $userId, string $tipo, array $datos): void
    {
        $negocio = (int) ($datos['business_id'] ?? 0);

        // Solo si va al dueño de esa misma tienda: sus compras o chats en otras tiendas no son de este panel.
        if (! in_array($tipo, self::TIPOS_DE_LA_TIENDA, true) || $negocio <= 0
            || ! app(NegocioDelUsuario::class)->administra($userId, $negocio)) {
            return;
        }

        // Con varios dueños el mismo aviso se crea una vez por cada uno; al panel le basta uno. El de chat va a uno solo.
        $clave = $negocio.'|'.$tipo.'|'.$aviso->message.'|'.json_encode($datos);
        if ($tipo !== 'mensaje_nuevo' && self::$ultimoDeLaTienda !== null && self::$ultimoDeLaTienda[0] === $clave
            && microtime(true) - self::$ultimoDeLaTienda[1] < 5) {
            return;
        }
        self::$ultimoDeLaTienda = [$clave, microtime(true)];

        try {
            broadcast(new AvisoDeLaTienda($aviso, $negocio));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el aviso a la tienda', [
                'notification_id' => $aviso->notification_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
