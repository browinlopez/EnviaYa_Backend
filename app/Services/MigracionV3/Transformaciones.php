<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use App\Services\PreordenDelChat;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Carbon\CarbonImmutable;

/** Las reglas de MySQL → V3 sin base de datos: lo que prueban las pruebas con datos inventados. */
final class Transformaciones
{
    // VERIFIED en la copia: los timestamp de MySQL leídos en UTC son la hora de pared de Bogotá.
    public const ZONA_DEL_ORIGEN = 'America/Bogota';

    public const MEDIOS_EN_LINEA = [2, 3, 4, 5, 6];

    public const EFECTIVO = 1;

    public const FIADO = 7;

    public const MEDIOS_DEL_MOSTRADOR = ['efectivo' => 1, 'transferencia' => 4, 'qr' => 5];

    /** Número de rol de la app → [ámbito, nombre] del catálogo `roles` (ADR-002). */
    public const ROLES = [
        1 => ['platform', 'buyer'], 2 => ['business', 'owner'], 3 => ['platform', 'courier'],
        4 => ['platform', 'admin_gestor'], 5 => ['complex', 'complex_admin'], 6 => ['complex', 'guard'],
        7 => ['platform', 'investor'],
    ];

    public const ROLES_DEL_CONJUNTO = ['dueno' => 'complex_admin', 'celador' => 'guard'];

    public const TIPOS_DE_GASTO = [
        'luz' => 'electricity', 'agua' => 'water', 'gas' => 'gas', 'arriendo' => 'rent',
        'internet' => 'internet', 'empleados' => 'payroll', 'transporte' => 'transport', 'otro' => 'other',
    ];

    public const FRECUENCIAS = ['mensual' => 'monthly', 'una_vez' => 'one_time'];

    public const PQRS_TIPOS = [
        'peticion' => 'request', 'queja' => 'complaint', 'reclamo' => 'claim',
        'sugerencia' => 'suggestion', 'felicitacion' => 'compliment',
    ];

    public const PQRS_CANALES = [
        'app' => 'app', 'whatsapp' => 'whatsapp', 'llamada' => 'phone_call', 'correo' => 'email', 'panel' => 'dashboard',
    ];

    public const PQRS_PRIORIDADES = ['baja' => 'low', 'media' => 'medium', 'alta' => 'high'];

    public const TIPOS_DE_INCIDENTE = [
        'accidente_transito' => 'traffic_accident', 'caida' => 'fall', 'robo' => 'theft', 'agresion' => 'assault',
        'extorsion' => 'extortion', 'falla_vehiculo' => 'vehicle_failure', 'condicion_insegura' => 'unsafe_condition',
        'otro' => 'other',
    ];

    public const GRAVEDADES = ['leve' => 'minor', 'moderado' => 'moderate', 'grave' => 'severe'];

    public const TIPOS_DE_PROMOCION = ['ninguno' => 'none', 'porcentaje' => 'percentage', 'nxm' => 'buy_x_pay_y'];

    public const MOVIMIENTOS_DE_EFECTIVO = ['recaudo' => 'collection', 'consignacion' => 'deposit', 'ajuste' => 'adjustment'];

    public const CANALES_DEL_DEPOSITO = ['consignacion' => 'bank_deposit', 'mostrador' => 'store_counter'];

    public const ESTADOS_DEL_DEPOSITO = ['pendiente' => 'pending', 'confirmada' => 'confirmed', 'rechazada' => 'rejected'];

    public const MOVIMIENTOS_DEL_FIADO = ['consumo' => 'charge', 'abono' => 'repayment', 'reverso' => 'reversal'];

    // De la más restrictiva a la menos: dos direcciones del mismo apartamento se quedan con la peor.
    public const RESIDENCIAS = ['rechazada' => 'rejected', 'pendiente' => 'pending', 'confirmada' => 'confirmed'];

    // Sin la columna (MySQL antes del cambio) todos autorizaban visitas: quedan confirmados.
    public static function residencia(?string $estado, ?string $anterior = null): string
    {
        $nuevo = self::RESIDENCIAS[$estado ?? 'confirmada'] ?? 'pending';
        $orden = array_values(self::RESIDENCIAS);

        return $anterior !== null && array_search($anterior, $orden, true) < array_search($nuevo, $orden, true)
            ? $anterior
            : $nuevo;
    }

    // La hora de pared de MySQL con su zona; en la V3 viaja con desfase para no depender de la sesión.
    public static function fecha(mixed $valor, string $zona = self::ZONA_DEL_ORIGEN): ?string
    {
        if ($valor === null || $valor === '' || str_starts_with((string) $valor, '0000-00-00')) {
            return null;
        }

        return CarbonImmutable::parse((string) $valor, $zona)->utc()->format('Y-m-d H:i:sP');
    }

    /** @return list<string> roles de plataforma; 2, 5 y 6 salen de las membresías */
    public static function rolesDePlataforma(int $rol, ?string $nivel): array
    {
        return match ($rol) {
            1 => ['buyer'],
            3 => ['courier'],
            4 => [$nivel === 'consulta' ? 'admin_consulta' : 'admin_gestor'],
            7 => ['investor'],
            default => [],
        };
    }

    /** @return array{sale_unit: string, display_unit: string|null, factor: int} */
    public static function unidad(?string $unidadDeAntes): array
    {
        $v3 = UnidadDeVenta::aLaV3($unidadDeAntes);

        return [...$v3, 'factor' => UnidadDeVenta::factor($v3['display_unit'])];
    }

    // La oferta en la unidad del kardex: la libra va en gramos (ADR-004 §1 y hecho 3).
    /**
     * @param  array<string, mixed>  $pb
     * @return array<string, mixed>
     */
    public static function oferta(array $pb): array
    {
        $u = self::unidad($pb['sale_unit'] ?? null);
        $f = $u['factor'];
        $min = $pb['min_qty'] !== null ? round((float) $pb['min_qty'] * $f, 3) : null;

        if ($u['display_unit'] === 'lb') {
            $min = max((float) UnidadDeVenta::PORCION_MINIMA_DE_LA_LIBRA, (float) ($min ?? 0));
        }

        return [
            'sale_unit' => $u['sale_unit'],
            'display_unit' => $u['display_unit'],
            'price' => round((float) $pb['price'] / $f, 4),
            'unit_cost' => $pb['costo'] !== null ? round((float) $pb['costo'] / $f, 4) : null,
            'min_qty' => $min !== null && $min > 0 ? $min : null,
            'step_qty' => $pb['step_qty'] !== null && (float) $pb['step_qty'] > 0 ? round((float) $pb['step_qty'] * $f, 3) : null,
        ];
    }

    /** @param array<string, mixed> $pb lo vendible de hoy (`amount` o `stock_weight`) en la unidad V3 */
    public static function saldo(array $pb): float
    {
        $u = self::unidad($pb['sale_unit'] ?? null);

        return $u['sale_unit'] === 'unit'
            ? (float) $pb['amount']
            : round((float) $pb['stock_weight'] * $u['factor'], 3);
    }

    // Una línea de pedido o mostrador: cantidad en la unidad del kardex y el precio que da su importe.
    /** @return array{quantity: float, unit_price: float, line_total: float, requested_by_unit: string|null} */
    public static function linea(?string $unidad, float $cantidad, float $precio, ?float $importe, ?string $pedidoPor): array
    {
        $u = self::unidad($unidad);
        $cantidadV3 = round($cantidad * $u['factor'], 3);
        $importe = round($importe ?? $precio * $cantidad, 2);
        $exacto = round(round($precio / $u['factor'], 4) * $cantidadV3, 2) === $importe;

        return [
            'quantity' => $cantidadV3,
            'unit_price' => $exacto ? round($precio / $u['factor'], 4) : PrecioDeLaLinea::unitario($importe, $cantidadV3),
            'line_total' => $importe,
            'requested_by_unit' => in_array($pedidoPor, ['cantidad', 'valor'], true) ? $pedidoPor : null,
        ];
    }

    // El estado 1–6 de hoy repartido en venta, entrega, pago e inventario (ADR-005 §1 y ADR-006).
    /**
     * @param  array<string, mixed>  $o  fila de `orderssales`
     * @return array{venta: string, entrega: string|null, pago: string, reserva: string, asignacion: bool, llego: bool, en_linea: bool, fiado: bool}
     */
    public static function planDelPedido(array $o, ?string $estadoDelPago): array
    {
        $estado = (int) $o['state'];
        $metodo = (int) $o['methods_id'];
        $enLinea = in_array($metodo, self::MEDIOS_EN_LINEA, true);
        $fiado = $metodo === self::FIADO;
        $recogida = (bool) $o['pickup'];
        $rechazado = $enLinea && ($o['payment_state'] === 'rejected' || $estadoDelPago === 'rejected');
        $pagado = $fiado || ($enLinea && ($o['payment_state'] === 'paid' || $estadoDelPago === 'approved'));
        $conDomiciliario = ! $recogida && $o['domiciliary_id'] !== null;

        $plan = match ($estado) {
            1 => ['venta' => $rechazado ? 'draft' : 'pending', 'entrega' => 'pending'],
            2 => ['venta' => 'confirmed', 'entrega' => $o['ready_at'] !== null ? 'ready' : 'pending'],
            3 => ['venta' => 'confirmed', 'entrega' => $o['llego_at'] !== null ? 'arrived' : 'dispatched'],
            4 => ['venta' => 'completed', 'entrega' => 'fulfilled'],
            5 => ['venta' => 'cancelled', 'entrega' => 'cancelled'],
            6 => ['venta' => 'confirmed', 'entrega' => 'failed'],
            default => throw new \InvalidArgumentException("Estado de pedido desconocido: {$estado}"),
        };

        $pago = match (true) {
            $plan['venta'] === 'completed' => 'succeeded',
            $plan['venta'] === 'cancelled' => $fiado ? 'refunded' : 'cancelled',
            $rechazado => 'failed',
            $pagado => 'succeeded',
            default => 'pending',
        };

        return [
            ...$plan,
            'pago' => $pago,
            'reserva' => match ($plan['venta']) {
                'completed' => 'consumed',
                'cancelled', 'draft' => 'none',
                default => 'active',
            },
            'asignacion' => $conDomiciliario && in_array($estado, [3, 4, 5, 6], true),
            'llego' => $o['llego_at'] !== null && in_array($estado, [3, 4, 6], true) && ! $recogida,
            'en_linea' => $enLinea,
            'fiado' => $fiado,
        ];
    }

    /** @return array{venta: string, pago: string} lo que fue de una venta de mostrador */
    public static function planDelMostrador(string $estadoDelPago, bool $esDeHoy): array
    {
        return match ($estadoDelPago) {
            'pagada' => ['venta' => 'completed', 'pago' => 'succeeded'],
            'esperando' => $esDeHoy ? ['venta' => 'pending', 'pago' => 'pending'] : ['venta' => 'cancelled', 'pago' => 'cancelled'],
            'rechazada' => ['venta' => 'cancelled', 'pago' => 'failed'],
            default => ['venta' => 'cancelled', 'pago' => 'cancelled'],
        };
    }

    // La API sigue con la fracción (0.20); la V3 guarda de 0 a 100 (ADR-009 hecho 36).
    public static function porcentaje(mixed $fraccion): ?float
    {
        return $fraccion === null ? null : round((float) $fraccion * 100, 2);
    }

    // Al peso o por valor se guarda lo pactado y no los toques de la tarjeta, como en el chat.
    /** @return list<array{product_id: int|null, name: string, quantity: float, price: float, requested_by_unit: string|null, agreed_amount: float|null}> */
    public static function lineasDeLaPreorden(mixed $json): array
    {
        $items = is_string($json) ? json_decode($json, true) : $json;

        return array_values(array_map(function ($i) {
            $pactada = PreordenDelChat::lineaPactada(is_array($i) ? $i : []);

            return [
                'product_id' => isset($i['product_id']) ? (int) $i['product_id'] : null,
                'name' => (string) ($i['name'] ?? 'Producto'),
                'quantity' => $pactada['quantity'],
                'price' => $pactada['unit_price'],
                'requested_by_unit' => $pactada['requested_by_unit'],
                'agreed_amount' => $pactada['agreed_amount'],
            ];
        }, is_array($items) ? $items : []));
    }

    /** @return array{status: string, sale: bool, confirmada: bool} la preorden de antes en la V3 (ADR-005 hecho 5) */
    public static function estadoDeLaPreorden(string $estado, bool $conPedido): array
    {
        return match (true) {
            $estado === 'paid' && $conPedido => ['status' => 'confirmed', 'sale' => true, 'confirmada' => true],
            $estado === 'cancelled' => ['status' => 'cancelled', 'sale' => false, 'confirmada' => false],
            in_array($estado, ['confirmed', 'paid'], true) => ['status' => 'pending', 'sale' => false, 'confirmada' => true],
            default => ['status' => 'pending', 'sale' => false, 'confirmada' => false],
        };
    }

    /** @return list<int> los pedidos que guardaba la entrada en su JSON */
    public static function pedidosDeLaEntrada(mixed $json): array
    {
        $lista = is_string($json) ? json_decode($json, true) : $json;

        return array_values(array_unique(array_filter(array_map(
            fn ($p) => is_array($p) ? (int) ($p['orderSales_id'] ?? 0) : (int) $p,
            is_array($lista) ? $lista : [],
        ))));
    }
}
