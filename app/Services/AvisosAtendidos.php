<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\AvisosActualizados;
use App\Models\Chat\Preorden;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexAssemblyProxy;
use App\Models\Conjunto\ComplexCase;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexMove;
use App\Models\Conjunto\ComplexPackage;
use App\Models\Conjunto\ComplexPayment;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Models\Domiciliary;
use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\EntregaDeLaVenta;
use App\Models\Order\OrdersSales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Un aviso deja de estar pendiente cuando se resuelve lo que pedía, aunque nadie lo haya tocado.
class AvisosAtendidos
{
    public const TEXTOS = [
        'leido' => 'Ya lo leíste',
        'aceptado' => 'Ya lo aceptaste',
        'tomado' => 'Ya lo tomaron',
        'tomado_por_ti' => 'Ya lo tomaste',
        'listo' => 'Ya está listo',
        'en_camino' => 'Ya salió',
        'en_la_puerta' => 'Ya llegó',
        'entregado' => 'Entregado',
        'cancelado' => 'Cancelado',
        'respondido' => 'Ya se respondió',
        'pedido_hecho' => 'Ya hiciste el pedido',
        'vencido' => 'Se venció',
        'revisado' => 'Ya se revisó',
        'recogido' => 'Ya se recogió',
    ];

    public const DEL_CHAT = ['mensaje_nuevo', 'preorden_respondida'];

    private const POR_ACEPTAR = ['pedido_nuevo'];

    private const POR_TOMAR = ['pedido_para_tomar', 'pedido_soltado'];

    private const ANTES_DE_SALIR = [
        ...self::POR_ACEPTAR, ...self::POR_TOMAR, 'pedido_aceptado', 'pedido_programado_pronto', 'pedido_programado_15',
        'recordatorio_programado', 'recordatorio_programado_15',
    ];

    // El último paso (entregado, cancelado) no va aquí: ese aviso sigue pendiente hasta que se lea.
    private const ANTES_DE_TERMINAR = [
        ...self::ANTES_DE_SALIR, 'pedido_en_camino', 'pedido_listo_para_recoger', 'domiciliario_en_porteria', 'domiciliario_llego',
        'entrega_asignada', 'pedido_devolviendo',
    ];

    public static function escuchar(): void
    {
        OrdersSales::updated(function (OrdersSales $v) {
            match (true) {
                $v->wasChanged('status') && $v->status === 'cancelled' => self::delPedido((int) $v->id, self::ANTES_DE_TERMINAR, 'cancelado'),
                $v->wasChanged('status') && $v->status === 'completed' => self::delPedido((int) $v->id, self::ANTES_DE_TERMINAR, 'entregado'),
                $v->wasChanged('accepted_at') && $v->accepted_at !== null => self::delPedido((int) $v->id, self::POR_ACEPTAR, 'aceptado'),
                default => null,
            };
        });

        // Lo que se recoge pasa por «salió» sin salir de la tienda: ahí manda «entregado».
        EntregaDeLaVenta::updated(function (EntregaDeLaVenta $e) {
            match (true) {
                $e->wasChanged('status') && $e->status === 'fulfilled' => self::delPedido($e->sale_id, self::ANTES_DE_TERMINAR, 'entregado'),
                $e->wasChanged('status') && $e->status === 'arrived' => self::delPedido($e->sale_id, [...self::ANTES_DE_SALIR, 'pedido_en_camino'], 'en_la_puerta'),
                $e->wasChanged('status') && $e->status === 'dispatched' && $e->type !== 'pickup' => self::delPedido($e->sale_id, self::ANTES_DE_SALIR, 'en_camino'),
                default => null,
            };
        });

        // Confirmada, pagada, cancelada o vencida: el «espera que confirmes» ya no pide nada.
        Preorden::updated(function (Preorden $p) {
            $como = match (true) {
                $p->wasChanged('status') && $p->status === 'cancelled' => 'cancelado',
                $p->wasChanged('status') && $p->status === 'confirmed', $p->wasChanged('confirmed_at') && $p->confirmed_at !== null => 'respondido',
                default => null,
            };
            if ($como !== null) {
                self::atender(['preorden_sin_responder'], 'chat_id', (int) $p->chat_id, $como);
            }
            if ($p->wasChanged('status') && $p->status === 'confirmed') {
                self::atender(['preorden_respondida'], 'chat_id', (int) $p->chat_id, 'pedido_hecho');
            }
        });

        AsignacionDeEntrega::created(function (AsignacionDeEntrega $a) {
            $quien = (int) Domiciliary::whereKey($a->courier_id)->value('user_id');
            self::delPedido($a->sale_id, self::POR_TOMAR, 'tomado_por_ti', $quien);
            self::delPedido($a->sale_id, self::POR_TOMAR, 'tomado');
        });

        self::alDecidir(ComplexAreaBooking::class, ComplexAreaBooking::PENDIENTE, 'reserva_por_aprobar', 'booking_id');
        self::alDecidir(ComplexMove::class, ComplexMove::PENDIENTE, 'mudanza_por_aprobar', 'move_id');
        self::alDecidir(ComplexPayment::class, ComplexPayment::POR_CONFIRMAR, 'pago_por_confirmar', 'payment_id');
        self::alDecidir(ComplexAssemblyProxy::class, ComplexAssemblyProxy::POR_APROBAR, 'poder_por_aprobar', 'proxy_id');

        ComplexUnitMembership::updated(function (ComplexUnitMembership $m) {
            if ($m->wasChanged('confirmation_status') && $m->confirmation_status !== ComplexUnitMembership::PENDIENTE) {
                self::atender(['residente_por_confirmar'], 'membership_id', (int) $m->getKey(), 'revisado');
            }
        });
        ComplexCensus::updated(function (ComplexCensus $c) {
            if ($c->wasChanged('reviewed_at') && $c->reviewed_at !== null) {
                self::atender(['censo_por_revisar'], 'census_id', (int) $c->getKey(), 'revisado');
            }
        });
        ComplexCase::updated(function (ComplexCase $c) {
            if (($c->wasChanged('answered_at') && $c->answered_at !== null) || ($c->wasChanged('status') && $c->status === ComplexCase::CERRADO)) {
                self::atender(['caso_por_responder', 'caso_sin_responder'], 'case_id', (int) $c->getKey(), 'respondido');
            }
        });
        ComplexPackage::updated(function (ComplexPackage $p) {
            if ($p->wasChanged('status') && $p->status !== ComplexPackage::EN_PORTERIA) {
                self::atender(['paquete_en_porteria', 'paquete_esperando'], 'package_id', (int) $p->getKey(), 'recogido');
            }
        });
    }

    /** @param  class-string<Model>  $modelo */
    private static function alDecidir(string $modelo, string $pendiente, string $tipo, string $clave): void
    {
        $modelo::updated(function ($fila) use ($pendiente, $tipo, $clave) {
            if ($fila->wasChanged('status') && $fila->getAttribute('status') !== $pendiente) {
                self::atender([$tipo], $clave, (int) $fila->getKey(), 'revisado');
            }
        });
    }

    /** @param  list<string>  $tipos */
    private static function delPedido(int $pedido, array $tipos, string $como, ?int $deQuien = null): void
    {
        self::atender($tipos, 'order_id', $pedido, $como, $deQuien);
    }

    public static function delChat(int $chatId, int $userId): void
    {
        self::atender(self::DEL_CHAT, 'chat_id', $chatId, 'leido', $userId);
    }

    // Lo llama quien lo marca a mano: al entregar, todo pedido pasa por «listo» aunque nadie lo marque.
    public static function pedidoListo(int $pedido): void
    {
        self::delPedido($pedido, ['pedido_aceptado'], 'listo');
    }

    public static function visita(int $solicitudId): void
    {
        self::atender(['visita_por_autorizar'], 'solicitud_id', $solicitudId, 'respondido');
    }

    // Una visita se vence sola, sin que nada la toque: se mira al abrir la campana.
    public static function visitasVencidas(int $userId): void
    {
        self::marcar(fn ($q) => $q->where('user_id', $userId)->where('type', 'visita_por_autorizar')
            ->whereExists(fn ($s) => $s->from('complex_entry_requests as r')->selectRaw('1')
                ->whereRaw("r.id::text = notifications.data->>'solicitud_id'")->where('r.expires_at', '<', now())), 'vencido');
    }

    /** @param  list<string>  $tipos */
    public static function atender(array $tipos, string $clave, int $valor, string $como, ?int $deQuien = null): void
    {
        self::marcar(fn ($q) => $q->whereIn('type', $tipos)->where("data->{$clave}", (string) $valor)
            ->when($deQuien !== null, fn ($q) => $q->where('user_id', $deQuien)), $como);
    }

    private static function marcar(callable $cuales, string $como): void
    {
        try {
            // Con punto de guardado: un fallo aquí no puede tumbar el pedido que se está moviendo.
            $filas = DB::transaction(function () use ($cuales, $como) {
                $ids = $cuales(DB::table('notifications')->whereNull('attended_at'))->pluck('user_id', 'id');
                if ($ids->isNotEmpty()) {
                    DB::table('notifications')->whereIn('id', $ids->keys())
                        ->update(['is_read' => true, 'attended_at' => now(), 'attended_as' => $como]);
                }

                return $ids;
            });
        } catch (\Throwable $e) {
            Log::warning('No se pudieron atender los avisos', ['como' => $como, 'error' => $e->getMessage()]);

            return;
        }

        DB::afterCommit(function () use ($filas, $como) {
            foreach ($filas->keys()->groupBy(fn ($id) => $filas[$id]) as $userId => $ids) {
                try {
                    broadcast(new AvisosActualizados((int) $userId, array_map('intval', $ids->all()), $como));
                } catch (\Throwable $e) {
                    Log::warning('No se pudo anunciar que el aviso ya se atendió', ['user_id' => $userId, 'error' => $e->getMessage()]);
                }
            }
        });
    }
}
