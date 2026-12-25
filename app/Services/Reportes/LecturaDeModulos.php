<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Exports\Conjunto\CifrasDelReporte;
use App\Queries\VentasSinCorte;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Frases arriba de cada módulo que dicen qué mirar para decidir; mismos tonos que los reportes.
class LecturaDeModulos
{
    public const MODULOS = [
        'ordenes' => 'ordenes',
        'domiciliarios' => 'domiciliarios',
        'negocios' => 'negocios',
        'productos' => 'productos',
        'conjuntos' => 'conjuntos',
        'cupones' => 'marketing.cupones',
        'pagos' => 'pagos',
        'liquidaciones' => 'liquidaciones',
    ];

    private const DIAS = 30;

    /** @return list<array{tono: string, texto: string}> */
    public function de(string $modulo): array
    {
        $frases = match ($modulo) {
            'ordenes' => $this->ordenes(),
            'domiciliarios' => $this->domiciliarios(),
            'negocios' => $this->negocios(),
            'productos' => $this->productos(),
            'conjuntos' => $this->conjuntos(),
            'cupones' => $this->cupones(),
            'pagos', 'liquidaciones' => $this->dinero($modulo),
            default => [],
        };

        return array_values(array_filter($frases));
    }

    private static function n(mixed $v, int $dec = 0): string
    {
        return number_format((float) $v, $dec, ',', '.');
    }

    /** «1 negocio» o «3 negocios». */
    private static function cuantos(int $n, string $uno, string $varios): string
    {
        return $n.' '.($n === 1 ? $uno : $varios);
    }

    private static function pesos(mixed $v): string
    {
        return '$ '.self::n($v);
    }

    /** Los primeros nombres de una lista, para no volcar veinte en una frase. */
    private static function nombres(array $filas, int $max = 3): string
    {
        $lista = array_map(fn ($f) => '«'.$f->name.'»', array_slice($filas, 0, $max));
        $resto = count($filas) - count($lista);

        return implode(', ', $lista).($resto > 0 ? " y {$resto} más" : '');
    }

    private function ordenes(): array
    {
        $desde = now()->subDays(self::DIAS);
        $etapas = DB::selectOne("
            select
              avg(extract(epoch from (s.accepted_at - s.created_at)) / 60) filter (where s.accepted_at is not null) as aceptar,
              avg(extract(epoch from (a.assigned_at - coalesce(s.accepted_at, s.created_at))) / 60) filter (where a.assigned_at is not null) as asignar,
              avg(extract(epoch from (s.completed_at - a.assigned_at)) / 60) filter (where s.completed_at is not null and a.assigned_at is not null) as llevar,
              count(*) filter (where s.status = 'completed') as entregados,
              count(*) filter (where s.status = 'cancelled') as cancelados,
              count(*) as total
            from sales s
            left join lateral (select min(assigned_at) assigned_at from delivery_assignments d where d.sale_id = s.id) a on true
            where s.channel <> 'pos' and s.status <> 'draft' and s.created_at >= ?", [$desde]);

        if ((int) $etapas->total === 0) {
            return [['tono' => 'info', 'texto' => 'No hubo pedidos de la app en los últimos '.self::DIAS.' días.']];
        }

        $tramos = array_filter([
            'que el negocio acepte' => $etapas->aceptar,
            'conseguir domiciliario' => $etapas->asignar,
            'llevarlo' => $etapas->llevar,
        ], fn ($v) => $v !== null);
        arsort($tramos);
        $lento = array_key_first($tramos);

        $negocio = DB::selectOne("
            select b.name, avg(extract(epoch from (s.accepted_at - s.created_at)) / 60) minutos, count(*) pedidos
            from sales s join businesses b on b.id = s.business_id
            where s.accepted_at is not null and s.created_at >= ? and s.channel <> 'pos'
            group by b.name having count(*) >= 3 order by minutos desc limit 1", [$desde]);
        $motivo = DB::selectOne("
            select coalesce(nullif(trim(cancellation_reason), ''), 'sin motivo') motivo, count(*) veces
            from sales where status = 'cancelled' and created_at >= ? group by 1 order by veces desc limit 1", [$desde]);
        $tasa = $etapas->cancelados / $etapas->total * 100;

        return [
            $lento !== null ? [
                'tono' => 'info',
                'texto' => 'Donde más se demora un pedido es en '.$lento.' ('.self::n($tramos[$lento], 1).' min en promedio).',
            ] : null,
            $negocio && (float) $negocio->minutos >= 10 ? [
                'tono' => 'ojo',
                'texto' => '«'.$negocio->name.'» tarda '.self::n($negocio->minutos, 1).' min en aceptar sus pedidos: es el más lento.',
            ] : null,
            $etapas->cancelados > 0 ? [
                'tono' => $tasa >= 10 ? 'mal' : 'info',
                'texto' => 'Se cancela el '.self::n($tasa, 1).' % de los pedidos'
                    .($motivo ? '; el motivo más común: «'.$motivo->motivo.'».' : '.'),
            ] : null,
        ];
    }

    private function domiciliarios(): array
    {
        $vencen = DB::select('
            select distinct u.name from courier_documents d join couriers c on c.id = d.courier_id join users u on u.id = c.user_id
            where d.expiration_date between current_date and current_date + 15 order by u.name');
        $vencidos = DB::select('
            select distinct u.name from courier_documents d join couriers c on c.id = d.courier_id join users u on u.id = c.user_id
            where d.expiration_date < current_date and c.status = 1 order by u.name');
        $quietos = DB::select("
            select u.name from couriers c join users u on u.id = c.user_id
            where c.status = 1 and not exists (
              select 1 from delivery_assignments a where a.courier_id = c.id and a.assigned_at >= now() - interval '14 days')
            order by u.name");
        $calle = DB::selectOne('
            select u.name, b.balance from v_courier_cash_balances b join couriers c on c.id = b.courier_id join users u on u.id = c.user_id
            where b.balance > 0 order by b.balance desc limit 1');

        return [
            $vencidos ? ['tono' => 'mal', 'texto' => 'Con documentos vencidos y aún activos: '.self::nombres($vencidos).'.'] : null,
            $vencen ? ['tono' => 'ojo', 'texto' => 'Se les vence un documento en 15 días: '.self::nombres($vencen).'.'] : null,
            $quietos ? ['tono' => 'info', 'texto' => self::cuantos(count($quietos), 'domiciliario activo', 'domiciliarios activos').' sin entregas en 14 días: '.self::nombres($quietos).'.'] : null,
            $calle ? ['tono' => 'ojo', 'texto' => $calle->name.' es quien más efectivo tiene en la calle ('.self::pesos($calle->balance).').'] : null,
        ];
    }

    private function negocios(): array
    {
        $sinVentas = DB::select("
            select b.name from businesses b where b.is_active and b.approval_status = 'aprobado'
            and not exists (select 1 from sales s where s.business_id = b.id and s.status = 'completed' and s.completed_at >= now() - interval '14 days')
            order by b.name");
        $porAprobar = (int) DB::scalar("select count(*) from businesses where approval_status = 'pendiente'");
        $cancela = DB::selectOne("
            select b.name, count(*) filter (where s.status = 'cancelled') * 100.0 / count(*) tasa
            from sales s join businesses b on b.id = s.business_id
            where s.created_at >= now() - interval '30 days' and s.status <> 'draft'
            group by b.name having count(*) >= 5 order by tasa desc limit 1");

        return [
            $porAprobar > 0 ? ['tono' => 'ojo', 'texto' => self::cuantos($porAprobar, 'negocio espera', 'negocios esperan').' aprobación para salir en la app.'] : null,
            $sinVentas ? ['tono' => 'ojo', 'texto' => self::cuantos(count($sinVentas), 'negocio activo', 'negocios activos').' sin ventas en 14 días: '.self::nombres($sinVentas).'. Vale la pena llamarlos.'] : null,
            $cancela && (float) $cancela->tasa >= 15 ? ['tono' => 'mal', 'texto' => '«'.$cancela->name.'» cancela el '.self::n($cancela->tasa, 1).' % de sus pedidos.'] : null,
        ];
    }

    private function productos(): array
    {
        $agotadosQueSeVenden = DB::select("
            select distinct coalesce(i.product_name, 'Producto') as name from inventory_stocks st
            join sale_items i on i.business_product_id = st.business_product_id
            join sales s on s.id = i.sale_id and s.status = 'completed' and s.completed_at >= now() - interval '30 days'
            where st.on_hand - st.reserved <= 0 order by 1");
        $sinRotar = DB::selectOne("
            select count(*) quietos, (select count(*) from inventory_stocks) total from inventory_stocks st
            where not exists (select 1 from sale_items i join sales s on s.id = i.sale_id
              where i.business_product_id = st.business_product_id and s.status = 'completed' and s.completed_at >= now() - interval '30 days')");

        return [
            $agotadosQueSeVenden ? ['tono' => 'mal', 'texto' => 'Agotados que sí se venden: '.self::nombres($agotadosQueSeVenden).'. Avisa al negocio para reponer.'] : null,
            (int) $sinRotar->total > 0 && $sinRotar->quietos / $sinRotar->total >= 0.5 ? [
                'tono' => 'ojo',
                'texto' => self::n($sinRotar->quietos).' de '.self::n($sinRotar->total).' productos no se vendieron en 30 días: revisa precios o fotos.',
            ] : null,
        ];
    }

    private function conjuntos(): array
    {
        $sinPedidos = DB::select("
            select c.name from residential_complexes c
            where exists (select 1 from v_complex_active_residents r where r.complex_id = c.id)
            and not exists (select 1 from sales s where s.complex_id = c.id and s.status = 'completed' and s.completed_at >= now() - interval '30 days')
            order by c.name");
        $pendientes = DB::selectOne("
            select count(*) vecinos, count(distinct complex_id) conjuntos from v_complex_active_residents where confirmation_status = 'pending'");

        return [
            (int) $pendientes->vecinos > 0 ? ['tono' => 'ojo', 'texto' => self::cuantos((int) $pendientes->vecinos, 'vecino espera', 'vecinos esperan').' confirmación en '
                .self::cuantos((int) $pendientes->conjuntos, 'conjunto', 'conjuntos').'.'] : null,
            $sinPedidos ? ['tono' => 'info', 'texto' => 'Con residentes pero sin pedidos en 30 días: '.self::nombres($sinPedidos).'. Buen lugar para una campaña.'] : null,
        ];
    }

    private function cupones(): array
    {
        $rinde = DB::select("
            select c.code as name, count(distinct d.sale_id) pedidos, sum(d.amount) costo, sum(s.total) ventas
            from coupons c join sale_discounts d on d.coupon_id = c.id join sales s on s.id = d.sale_id and s.status = 'completed'
            where s.completed_at >= now() - interval '30 days' group by c.code order by sum(s.total) / nullif(sum(d.amount), 0) desc");
        $porAcabarse = DB::select('
            select u.code as name from v_coupon_usage u join coupons c on c.id = u.coupon_id
            where c.status = 1 and u.max_uses is not null and u.reserved_or_used >= u.max_uses * 0.8');
        $vencen = DB::select("select code as name from coupons where status = 1 and ends_at between now() and now() + interval '7 days' order by ends_at");
        $mejor = $rinde[0] ?? null;
        $peor = count($rinde) > 1 ? end($rinde) : null;

        return [
            $mejor ? ['tono' => 'bien', 'texto' => 'El cupón que más rinde es '.$mejor->name.': '.self::pesos($mejor->ventas).' en ventas por '.self::pesos($mejor->costo).' de descuento ('.$mejor->pedidos.' pedidos).'] : null,
            $peor && (float) $peor->ventas < (float) $peor->costo * 3 ? ['tono' => 'ojo', 'texto' => $peor->name.' rinde poco: '.self::pesos($peor->ventas).' en ventas por '.self::pesos($peor->costo).' de descuento.'] : null,
            $porAcabarse ? ['tono' => 'ojo', 'texto' => 'Casi sin usos disponibles: '.self::nombres($porAcabarse).'.'] : null,
            $vencen ? ['tono' => 'info', 'texto' => 'Vencen esta semana: '.self::nombres($vencen).'.'] : null,
            ! $rinde ? ['tono' => 'info', 'texto' => 'Ningún cupón se usó en pedidos entregados en los últimos 30 días.'] : null,
        ];
    }

    private function dinero(string $modulo): array
    {
        $calle = DB::selectOne('select coalesce(sum(balance), 0) total, count(*) filter (where balance > 0) cuantos from v_courier_cash_balances');
        $borradores = DB::selectOne("select count(*) cuantos, min(period_end) desde from settlements where status = 'draft'");

        return [
            ...($modulo === 'liquidaciones' ? $this->cortesPorHacer() : []),
            (float) $calle->total > 0 ? ['tono' => 'ojo', 'texto' => self::pesos($calle->total).' en efectivo siguen en la calle con '.self::cuantos((int) $calle->cuantos, 'domiciliario', 'domiciliarios').'.'] : null,
            (int) $borradores->cuantos > 0 ? [
                'tono' => $modulo === 'liquidaciones' ? 'ojo' : 'info',
                'texto' => self::cuantos((int) $borradores->cuantos, 'corte en borrador espera', 'cortes en borrador esperan')
                    .' aprobación; el más viejo cierra el '.self::dia((string) $borradores->desde).'.',
            ] : null,
        ];
    }

    private static function dia(string $fecha): string
    {
        return CifrasDelReporte::fechaCorta(CarbonImmutable::parse($fecha));
    }

    // Si las tiendas que vendieron hoy ya tienen corte, y qué tiendas arrastran días sin corte.
    /** @return list<?array{tono: string, texto: string}> */
    private function cortesPorHacer(): array
    {
        $r = VentasSinCorte::resumen();
        $hoy = collect($r['dias'])->firstWhere('fecha', $r['hasta']);
        $frases = [];

        if ($hoy !== null) {
            $faltan = count($hoy['sin_corte']);
            $quienes = self::nombres(array_map(fn ($t) => (object) $t, $hoy['sin_corte']));
            $vendieron = $hoy['vendieron'] === 1 ? 'Hoy vendió 1 tienda' : "Hoy vendieron {$hoy['vendieron']} tiendas";
            $frases[] = [
                'tono' => $faltan > 0 ? 'info' : 'bien',
                'texto' => $vendieron.match (true) {
                    $faltan === 0 => $hoy['vendieron'] === 1 ? ' y ya tiene corte.' : ' y todas tienen corte.',
                    $faltan === $hoy['vendieron'] => ($faltan === 1 ? ' y no tiene corte todavía: ' : ' y ninguna tiene corte todavía: ').$quienes.'.',
                    default => ': '.self::cuantos($hoy['con_corte'], 'ya tiene', 'ya tienen').' corte y '.$faltan.' no ('.$quienes.').',
                },
            ];
        }

        // Los días de antes de hoy: los de hoy ya se dicen arriba.
        $pendientes = array_values(array_filter(array_map(fn ($n) => [...$n,
            'dias' => array_values(array_filter($n['dias'], fn ($d) => $d['fecha'] < $r['hasta']))], $r['negocios']),
            fn ($n) => $n['dias'] !== []));
        if ($pendientes !== []) {
            $lista = array_map(fn ($n) => '«'.$n['name'].'» desde el '.self::dia($n['primer_dia'])
                .' ('.self::cuantos(count($n['dias']), 'día', 'días').')', array_slice($pendientes, 0, 3));
            $resto = count($pendientes) - count($lista);
            $frases[] = [
                'tono' => 'ojo',
                'texto' => self::cuantos(count($pendientes), 'tienda tiene', 'tiendas tienen').' días anteriores sin corte: '
                    .implode(', ', $lista).($resto > 0 ? " y {$resto} más" : '').'.',
            ];
        }

        return $frases;
    }
}
