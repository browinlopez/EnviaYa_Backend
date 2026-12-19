<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Lo vendido de una tienda: la app y el chat entregados, más el mostrador (canal `pos`).
final class VentasDelNegocio
{
    // Lo de la tienda: productos menos el descuento que ella paga; el domicilio no es venta suya.
    public const IMPORTE_APP = 'sales.subtotal - '.DescuentoDeLaVenta::DE_LA_TIENDA_SQL;

    /** @return EloquentBuilder<OrdersSales> */
    public static function pedidosDeLaApp(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): EloquentBuilder
    {
        return OrdersSales::query()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$desde, $hasta]);
    }

    // El mostrador: ventas `pos` completadas, con el medio de su pago como `forma_de_pago` de antes.
    public static function delMostrador(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Builder
    {
        return DB::table('sales')
            ->where('sales.business_id', $negocio)
            ->where('sales.channel', 'pos')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$desde, $hasta]);
    }

    // La congelada al vender: cambiar la tasa después no reescribe lo que ya se cobró.
    public static function comision(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): float
    {
        $app = self::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->sum('sales.platform_fee');

        // Lo que cobró la pasarela por los QR del mostrador también sale de la cuenta.
        $qr = self::delMostrador($negocio, $desde, $hasta)
            ->join('payments as p', fn ($j) => $j->on('p.sale_id', '=', 'sales.id')->where('p.status', 'succeeded'))
            ->sum('p.gateway_fee');

        return (float) $app + (float) $qr;
    }

    /** @return array{ventas: float, ventas_app: float, ventas_mostrador: float, cuantas: int, cuantas_app: int, cuantas_mostrador: int, ticket_promedio: float} */
    public static function entre(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $app = self::pedidosDeLaApp($negocio, $desde, $hasta)
            ->withoutEagerLoads()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM('.self::IMPORTE_APP.'), 0) as importe')
            ->toBase()
            ->first();

        $mostrador = self::delMostrador($negocio, $desde, $hasta)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(sales.total), 0) as importe')
            ->first();

        $ventasApp = round((float) ($app->importe ?? 0), 2);
        $ventasMostrador = round((float) ($mostrador->importe ?? 0), 2);
        $cuantasApp = (int) ($app->n ?? 0);
        $cuantasMostrador = (int) ($mostrador->n ?? 0);
        $cuantas = $cuantasApp + $cuantasMostrador;
        $ventas = round($ventasApp + $ventasMostrador, 2);

        return [
            'ventas' => $ventas,
            'ventas_app' => $ventasApp,
            'ventas_mostrador' => $ventasMostrador,
            'cuantas' => $cuantas,
            'cuantas_app' => $cuantasApp,
            'cuantas_mostrador' => $cuantasMostrador,
            'ticket_promedio' => $cuantas ? round($ventas / $cuantas, 2) : 0.0,
        ];
    }

    public const EN_CURSO = [OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO, OrdersSales::DEVOLVIENDO];

    /** @return array{hoy: int, de_antes: int} */
    public static function enCurso(int $negocio, CarbonInterface $dia): array
    {
        $desde = $dia->copy()->startOfDay();
        $hasta = $dia->copy()->addDay()->startOfDay();
        $base = fn () => OrdersSales::query()->withoutEagerLoads()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->enEstado(self::EN_CURSO);

        $hoy = $base()->where(fn ($r) => self::delDia($r, $desde, $hasta))->count();
        $deAntes = $base()->where(fn ($r) => $r
            ->where(fn ($s) => $s->whereRaw('NOT '.OrdersSales::PROGRAMADO_SQL)->where('sales.created_at', '<', $desde))
            ->orWhere(fn ($s) => $s->whereRaw(OrdersSales::PROGRAMADO_SQL)
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' < ?', [$desde])))
            ->count();

        return ['hoy' => $hoy, 'de_antes' => $deAntes];
    }

    // Un programado cuenta el día para el que se programó; los demás, el día en que se pidieron.
    /** @param EloquentBuilder<OrdersSales> $r */
    public static function delDia(EloquentBuilder $r, CarbonInterface $desde, CarbonInterface $hasta): EloquentBuilder
    {
        return $r
            ->where(fn ($s) => $s->whereRaw('NOT '.OrdersSales::PROGRAMADO_SQL)
                ->where('sales.created_at', '>=', $desde)->where('sales.created_at', '<', $hasta))
            ->orWhere(fn ($s) => $s->whereRaw(OrdersSales::PROGRAMADO_SQL)
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' >= ?', [$desde])
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' < ?', [$hasta]));
    }

    /** @return array{total: int, app: int, mostrador: int} */
    public static function pedidosDelDia(int $negocio, CarbonInterface $dia): array
    {
        $desde = $dia->copy()->startOfDay();
        $hasta = $dia->copy()->endOfDay();

        $app = OrdersSales::query()->withoutEagerLoads()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->where('sales.status', '!=', 'cancelled')
            ->whereBetween('sales.created_at', [$desde, $hasta])
            ->count();

        $mostrador = self::delMostrador($negocio, $desde, $hasta)->count();

        return ['total' => $app + $mostrador, 'app' => $app, 'mostrador' => $mostrador];
    }
}
