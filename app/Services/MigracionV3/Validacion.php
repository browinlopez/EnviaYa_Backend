<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Services\Identidad\RolesDelUsuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** El informe de la migración: solo conteos, sumas e ids técnicos, nunca datos de una persona. */
final class Validacion
{
    /** @var list<string> */
    private array $l = [];

    private int $diferencias = 0;

    public function __construct(private readonly Contexto $c) {}

    /** @return list<string> */
    public function informe(): array
    {
        $this->l[] = 'Validación MySQL → V3 ('.$this->c->db()->getDatabaseName().') '.$this->c->ahora->toDateTimeString().' UTC';
        $this->pasos();
        $this->conteos();
        $this->estados();
        $this->dinero();
        $this->inventario();
        $this->roles();
        $this->derivados();
        $this->hallazgos();
        $this->l[] = '';
        $this->l[] = "Diferencias sin explicar: {$this->diferencias}";

        return $this->l;
    }

    private function titulo(string $t): void
    {
        $this->l[] = '';
        $this->l[] = "== {$t} ==";
    }

    private function fila(string $que, float|int $mysql, float|int $v3, string $nota = '', float|int|null $esperado = null): void
    {
        $esperado ??= $mysql;
        $ok = abs((float) $esperado - (float) $v3) < 0.005;
        if (! $ok) {
            $this->diferencias++;
        }
        $this->l[] = sprintf('%-34s %16s %16s  %s %s', $que, $this->n($mysql), $this->n($v3), $ok ? 'OK ' : 'DIF', $nota);
    }

    private function n(float|int $v): string
    {
        return is_int($v) || floor($v) == $v ? number_format($v, 0, ',', '.') : number_format($v, 2, ',', '.');
    }

    private function v3(string $sql): float
    {
        return (float) ($this->c->db()->selectOne($sql)->v ?? 0);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function origen(string $tabla): Collection
    {
        return collect($this->c->filas($tabla));
    }

    private function pasos(): void
    {
        $this->titulo('Pasos');
        foreach ($this->c->db()->table('migracion.steps')->orderBy('started_at')->get() as $p) {
            $seg = $p->finished_at !== null ? CarbonImmutable::parse($p->started_at)->diffInMilliseconds(CarbonImmutable::parse($p->finished_at)) / 1000 : null;
            $this->l[] = sprintf('%-20s %8s filas  %s', $p->name, $p->row_count, $seg === null ? 'SIN TERMINAR' : round($seg, 1).' s');
        }
    }

    private function conteos(): void
    {
        $this->titulo('Filas por entidad (MySQL | V3)');
        $retenidos = fn (string $tabla) => (int) $this->c->db()->table('migracion.findings')->where('entity', $tabla)
            ->where('kind', 'retencion')->get()->sum(fn ($h) => (int) $h->decision);
        $tokensVencidos = (int) $this->c->db()->table('migracion.findings')->where('entity', 'personal_access_tokens')->get()->sum(fn ($h) => (int) $h->decision);
        $pares = [
            ['user', 'users'], ['buyer', 'buyers'], ['owner', 'owners'], ['domiciliary', 'couriers'], ['business', 'businesses'],
            ['owner_busines', 'business_owners'], ['business_domiciliary', 'business_couriers'],
            ['business_user_affiliations', 'business_customers'], ['business_user_favorites', 'business_user_favorites'],
            ['business_reviews', 'business_reviews'], ['residential_complexes', 'residential_complexes'],
            ['complex_staff', 'complex_staff'], ['complex_shifts', 'complex_shifts'], ['user_address', 'user_addresses'],
            ['category', 'categories'], ['product_groups', 'product_groups'], ['products', 'products'],
            ['product_aliases', 'product_aliases'], ['products_business', 'business_products'], ['catalog_uploads', 'catalog_uploads'],
            ['media_files', 'media_files'], ['device_tokens', 'device_tokens'], ['promotions', 'promotions'],
            ['promotion_products', 'promotion_products'], ['advertisers', 'advertisers'], ['coupons', 'coupons'],
            ['store_credits', 'store_credits'],
            ['store_credit_movements', 'store_credit_movements'], ['cash_movements', 'cash_movements'], ['cash_deposits', 'cash_deposits'],
            ['domiciliary_reviews', 'courier_reviews'], ['safety_incidents', 'safety_incidents'], ['chats', 'chats'],
            ['messages', 'messages'], ['chat_participants', 'chat_participants'], ['preorders', 'preorders'],
            ['preorder_events', 'preorder_events'], ['pqrs', 'support_requests'], ['client_errors', 'client_errors'],
            ['complex_entries', 'complex_entries'], ['settlements', 'settlements'], ['gastos_del_negocio', 'business_expenses'],
            ['gastos_del_mes', 'monthly_expenses'], ['invoices', 'invoices'], ['platform_settings', 'platform_settings'],
        ];
        foreach ($pares as [$origen, $destino]) {
            $this->fila("{$origen} → {$destino}", $this->origen($origen)->count(), $this->c->db()->table($destino)->count());
        }

        $geo = $this->origen('order_geolocation')->count();
        $this->fila('order_geolocation → courier_location', $geo, $this->c->db()->table('courier_location_history')->count(), 'menos retención 90 d', $geo - $retenidos('order_geolocation'));
        $avisos = $this->origen('notifications')->count();
        $this->fila('notifications', $avisos, $this->c->db()->table('notifications')->count(), 'menos leídos > 90 d', $avisos - $retenidos('notifications'));
        $tokens = $this->origen('personal_access_tokens')->count();
        $this->fila('personal_access_tokens', $tokens, $this->c->db()->table('personal_access_tokens')->count(), 'solo vigentes', $tokens - $tokensVencidos);
        $this->fila('audits → audit.audits', $this->origen('audits')->count(), $this->c->db()->table('audit.audits')->count());

        $desfase = (int) $this->origen('orderssales')->max('orderSales_id');
        $this->fila('orderssales → sales app/chat', $this->origen('orderssales')->count(), $this->v3("SELECT count(*) v FROM app.sales WHERE channel <> 'pos'"));
        $this->fila('ventas_mostrador → sales pos', $this->origen('ventas_mostrador')->count(), $this->v3("SELECT count(*) v FROM app.sales WHERE channel = 'pos'"));
        $this->fila('orderssales_detail → sale_items', $this->origen('orderssales_detail')->count(), $this->v3("SELECT count(*) v FROM app.sale_items WHERE sale_id <= {$desfase}"));
        $this->fila('ventas_mostrador_lineas → items', $this->origen('ventas_mostrador_lineas')->count(), $this->v3("SELECT count(*) v FROM app.sale_items WHERE sale_id > {$desfase}"));
        $this->fila('payments (MySQL) conservados', $this->origen('payments')->count(), $this->c->db()->table('payments')->whereIn('id', $this->origen('payments')->pluck('payments_id'))->count());
        $items = $this->origen('settlement_items')->count() + $this->origen('ventas_mostrador')->whereNotNull('settlement_id')->count();
        $this->fila('settlement_items (+ QR)', $items, $this->c->db()->table('settlement_items')->count());
        $this->fila('organizations (una por NIT)', $this->origen('business')->count(), $this->c->db()->table('organizations')->count(), 'comparten NIT',
            $this->origen('business')->count() - $this->c->db()->table('migracion.findings')->where('kind', 'nit_compartido')->count());
    }

    private function estados(): void
    {
        $this->titulo('Pedidos por estado 1–6 (MySQL | V3 calculado)');
        $v3 = collect($this->c->db()->select(
            'SELECT ('.OrdersSales::ESTADO_SQL.') AS e, count(*) AS n, sum(sales.total) AS t FROM app.sales'
            ." LEFT JOIN app.sale_fulfillments f ON f.sale_id = sales.id WHERE sales.channel <> 'pos' GROUP BY 1",
        ))->keyBy('e');
        foreach ($this->origen('orderssales')->groupBy('state')->sortKeys() as $estado => $filas) {
            $this->fila("estado {$estado}: pedidos", $filas->count(), (int) ($v3[$estado]->n ?? 0));
            $this->fila("estado {$estado}: total", round((float) $filas->sum('total'), 2), round((float) ($v3[$estado]->t ?? 0), 2));
        }
        $this->fila('pedidos con pago rechazado → draft', $this->origen('orderssales')->where('state', 1)->where('payment_state', 'rejected')->count(),
            $this->v3("SELECT count(*) v FROM app.sales WHERE status = 'draft'"), 'ADR-006 hecho 3 (cuentan en estado 1)');
    }

    private function dinero(): void
    {
        $this->titulo('Dinero');
        $pedidos = $this->origen('orderssales');
        $pos = $this->origen('ventas_mostrador');
        $zona = $this->c->zonaDelOrigen;

        $mes = fn ($fecha) => CarbonImmutable::parse((string) $fecha, $zona)->format('Y-m');
        $celdas = [];
        foreach ($pedidos as $o) {
            $celdas[$o['busines_id'].'|'.$mes($o['sale_date'] ?? $o['created_at']).'|app'] = ($celdas[$o['busines_id'].'|'.$mes($o['sale_date'] ?? $o['created_at']).'|app'] ?? 0) + (float) $o['total'];
        }
        foreach ($pos as $v) {
            $celdas[$v['busines_id'].'|'.$mes($v['vendida_at']).'|pos'] = ($celdas[$v['busines_id'].'|'.$mes($v['vendida_at']).'|pos'] ?? 0) + (float) $v['total'];
        }
        $v3 = collect($this->c->db()->select(
            "SELECT business_id || '|' || to_char(created_at AT TIME ZONE ?, 'YYYY-MM') || '|' || CASE WHEN channel = 'pos' THEN 'pos' ELSE 'app' END AS k,"
            .' sum(total) AS t FROM app.sales GROUP BY 1',
            [$zona],
        ))->pluck('t', 'k')->map(fn ($t) => (float) $t)->all();
        $malas = count(array_filter(array_keys($celdas + $v3), fn ($k) => abs(($celdas[$k] ?? 0) - ($v3[$k] ?? 0)) >= 0.005));
        $this->fila('celdas negocio × mes × canal', count($celdas), count($v3));
        $this->fila('celdas con total distinto', 0, $malas);
        $this->fila('total pedidos', round((float) $pedidos->sum('total'), 2), $this->v3("SELECT sum(total) v FROM app.sales WHERE channel <> 'pos'"));
        $this->fila('total mostrador', round((float) $pos->sum('total'), 2), $this->v3("SELECT sum(total) v FROM app.sales WHERE channel = 'pos'"));

        $this->descuentos();

        $pagado = (float) $this->origen('payments')->where('payment_status', 1)->sum('amount');
        $fiado = (float) $pedidos->where('methods_id', 7)->where('state', '<>', 5)->sum('total');
        $this->fila('cobrado pedidos (payments=1 + fiado)', round($pagado + $fiado, 2),
            $this->v3("SELECT sum(p.amount) v FROM app.payments p JOIN app.sales s ON s.id = p.sale_id WHERE p.status = 'succeeded' AND s.status <> 'cancelled' AND s.channel <> 'pos'"));
        $this->fila('cobrado mostrador', round((float) $pos->where('estado_pago', 'pagada')->sum('total'), 2),
            $this->v3("SELECT sum(p.amount) v FROM app.payments p JOIN app.sales s ON s.id = p.sale_id WHERE p.status = 'succeeded' AND s.channel = 'pos'"));
        $this->fila('comisión pasarela mostrador', round((float) $pos->sum('comision_pasarela'), 2), $this->v3('SELECT sum(gateway_fee) v FROM app.payments'));
        $this->fila('devoluciones de pagos (MySQL refund_*)', $this->origen('payments')->whereNotNull('refund_status')->count(),
            $this->v3("SELECT count(*) v FROM app.payment_refunds WHERE idempotency_key NOT LIKE 'cancelacion:%'"));
        $reversos = $this->origen('store_credit_movements')->where('type', 'reverso');
        $this->fila('reversos del fiado', round((float) $reversos->sum('amount'), 2), $this->v3("SELECT sum(amount) v FROM app.store_credit_movements WHERE type = 'reversal'"));

        $saldos = $this->origen('store_credit_movements')->groupBy('store_credit_id')->map(fn ($m) => round((float) $m->sum('amount'), 2));
        $saldosV3 = collect($this->c->db()->select('SELECT store_credit_id AS id, balance FROM app.v_store_credit_balances'))->pluck('balance', 'id');
        $this->fila('cuentas de fiado con saldo igual', $this->origen('store_credits')->count(),
            $this->origen('store_credits')->filter(fn ($s) => abs(($saldos[$s['id']] ?? 0) - (float) ($saldosV3[$s['id']] ?? 0)) < 0.005)->count());
        $this->fila('saldo total del fiado', round((float) $saldos->sum(), 2), $this->v3('SELECT sum(balance) v FROM app.v_store_credit_balances'));
        $this->fila('cuentas por encima de su cupo', 0, $this->v3('SELECT count(*) v FROM app.v_store_credit_balances WHERE balance > credit_limit'), 'informativo', $this->v3('SELECT count(*) v FROM app.v_store_credit_balances WHERE balance > credit_limit'));

        $caja = $this->origen('cash_movements')->groupBy('domiciliary_id')->map(fn ($m) => round((float) $m->sum('amount'), 2));
        $cajaV3 = collect($this->c->db()->select('SELECT courier_id AS id, balance FROM app.v_courier_cash_balances'))->pluck('balance', 'id');
        $this->fila('domiciliarios con efectivo igual', $caja->count(), $caja->filter(fn ($s, $id) => abs($s - (float) ($cajaV3[$id] ?? 0)) < 0.005)->count());
        $this->fila('efectivo en manos (total)', round((float) $caja->sum(), 2), $this->v3('SELECT sum(balance) v FROM app.v_courier_cash_balances'));

        $cortes = $this->origen('settlements');
        $this->fila('cortes: neto a pagar', round((float) $cortes->sum('net_payable'), 2), $this->v3('SELECT sum(net_payable) v FROM app.settlements'));
        $this->fila('cortes: bruto', round((float) $cortes->sum('gross'), 2), $this->v3('SELECT sum(gross) v FROM app.settlements'));
        $this->fila('cortes pagados (giros)', $cortes->where('state', 2)->count(), $this->v3("SELECT count(DISTINCT settlement_id) v FROM app.payouts WHERE status = 'paid'"));
        $this->fila('cortes: lo pagado', round((float) $cortes->where('state', 2)->where('net_payable', '>', 0)->sum('net_payable'), 2), $this->v3("SELECT sum(amount) v FROM app.payouts WHERE status = 'paid'"));
        $this->fila('comprobantes: total', round((float) $this->origen('invoices')->sum('total'), 2), $this->v3('SELECT sum(total) v FROM app.invoices'));
        $this->fila('gastos: monto', round((float) $this->origen('gastos_del_negocio')->sum('monto'), 2), $this->v3('SELECT sum(amount) v FROM app.business_expenses'));
    }

    // ADR-009 hecho 40: lo que paga cada uno, contado desde MySQL sin pasar por el paso `pedidos`.
    private function descuentos(): void
    {
        $cupones = $this->origen('coupons')->keyBy('id');
        $fuente = fn ($id) => DescuentoDeLaVenta::quienPagaElCupon($cupones[$id]['advertiser_id'] ?? null, $cupones[$id]['business_id'] ?? null);
        $canjes = $this->origen('coupon_redemptions')->where('discount', '>', 0)->groupBy('order_id');
        $promos = $this->origen('orders_promotions')->whereNotNull('promotion_id')->groupBy('orderSales_id');
        $esperado = ['business' => 0.0, 'platform' => 0.0, 'advertiser' => 0.0];
        foreach ($this->origen('orderssales')->where('discount', '>', 0) as $o) {
            $deCupones = 0.0;
            foreach ($canjes[$o['orderSales_id']] ?? [] as $r) {
                $esperado[$fuente($r['coupon_id'])] += (float) $r['discount'];
                $deCupones += (float) $r['discount'];
            }
            $sinCanje = $deCupones == 0 && ($o['coupon_id'] ?? null) !== null && ! isset($promos[$o['orderSales_id']]);
            $esperado[$sinCanje ? $fuente($o['coupon_id']) : 'business'] += (float) $o['discount'] - $deCupones;
        }
        // La promoción del mostrador la paga la tienda; sin la columna (copia vieja) suma cero.
        $mostrador = (float) $this->origen('ventas_mostrador')->sum(fn ($v) => (float) ($v['descuento'] ?? 0));
        $esperado['business'] += $mostrador;

        $v3 = collect($this->c->db()->select('SELECT funding_source AS f, sum(amount) AS t FROM app.sale_discounts GROUP BY 1'))->pluck('t', 'f');
        $this->fila('descuentos: total', round((float) $this->origen('orderssales')->sum('discount') + $mostrador, 2), $this->v3('SELECT sum(amount) v FROM app.sale_discounts'));
        foreach ($esperado as $quien => $monto) {
            $this->fila("descuentos que paga: {$quien}", round($monto, 2), round((float) ($v3[$quien] ?? 0), 2));
        }
    }

    private function inventario(): void
    {
        $this->titulo('Inventario por oferta (amount/stock_weight de MySQL en la unidad V3 | vendible V3)');
        $v3 = collect($this->c->db()->select('SELECT business_product_id AS id, sellable_available AS s FROM app.v_inventory_availability'))
            ->pluck('s', 'id');
        $distintas = [];
        $negativas = 0;
        $libras = 0;
        $vencidas = 0;
        $suma = 0.0;
        $hoyEn = $this->c->ahora->setTimezone($this->c->zonaDelOrigen)->toDateString();
        foreach ($this->c->filas('products_business') as $pb) {
            $hoy = Transformaciones::saldo($pb);
            // ADR-004 hecho 4: con el lote vencido la V3 no lo deja vender; MySQL lo seguía mostrando.
            if ($pb['expiration_date'] !== null && (string) $pb['expiration_date'] < $hoyEn) {
                $vencidas++;

                continue;
            }
            $suma += $hoy;
            $negativas += $hoy < 0 ? 1 : 0;
            $libras += $pb['sale_unit'] === 'libra' ? 1 : 0;
            if (abs($hoy - (float) ($v3[$pb['busines_products_id']] ?? 0)) >= 0.0005) {
                $distintas[] = (int) $pb['busines_products_id'];
            }
        }
        $total = count($this->c->filas('products_business')) - $vencidas;
        $this->fila('ofertas con el mismo vendible', $total, $total - count($distintas), 'sin las de lote vencido');
        $this->l[] = "  ofertas con lote vencido (no vendibles en la V3): {$vencidas}";
        $this->fila('ofertas con saldo negativo en MySQL', $negativas, (int) $this->v3('SELECT count(*) v FROM app.v_inventory_availability WHERE sellable_available < 0'));
        $this->l[] = "  ofertas en libras (×500 a gramos): {$libras}";
        if ($distintas !== []) {
            $this->l[] = '  ofertas distintas (ids): '.implode(', ', array_slice($distintas, 0, 20)).(count($distintas) > 20 ? ' …' : '');
        }
        $this->fila('suma del vendible (sin vencidas)', round($suma, 3), round($this->v3(
            'SELECT sum(a.sellable_available) v FROM app.v_inventory_availability a WHERE NOT EXISTS (SELECT 1 FROM app.inventory_batches b'
            ." WHERE b.business_product_id = a.business_product_id AND b.expiration_date < (now() AT TIME ZONE 'America/Bogota')::date)",
        ), 3));
    }

    private function roles(): void
    {
        $this->titulo('Usuarios por rol (rol de MySQL | rol calculado en la V3)');
        $calculado = collect($this->c->db()->select('SELECT u.id, '.RolesDelUsuario::sqlDelRol('u.id').' AS rol FROM app.users u'))->pluck('rol', 'id');
        foreach ($this->origen('user')->groupBy('rol')->sortKeys() as $rol => $usuarios) {
            $iguales = $usuarios->filter(fn ($u) => (int) ($calculado[$u['user_id']] ?? 0) === (int) $rol)->count();
            $otros = $usuarios->reject(fn ($u) => (int) ($calculado[$u['user_id']] ?? 0) === (int) $rol)
                ->countBy(fn ($u) => $calculado[$u['user_id']] ?? 'sin rol')->map(fn ($n, $r) => "{$r}:{$n}")->implode(' ');
            $this->fila("rol {$rol}", $usuarios->count(), $iguales, $otros !== '' ? "calculado distinto → {$otros}" : '');
        }
        $consulta = $this->origen('user')->where('rol', 4)->where('access_level', 'consulta')->count();
        $this->fila('admins de consulta', $consulta, (int) $this->v3("SELECT count(*) v FROM app.user_roles ur JOIN app.roles r ON r.id = ur.role_id WHERE r.name = 'admin_consulta'"));
    }

    // Lo que guardan los triggers se vuelve a sumar desde los movimientos: si no cuadra, algo se saltó.
    private function derivados(): void
    {
        $this->titulo('Saldos derivados recalculados');
        $this->fila('stocks con físico ≠ Σ movimientos', 0, $this->v3(
            'SELECT count(*) v FROM app.inventory_stocks s WHERE s.on_hand <> (SELECT coalesce(sum(m.quantity_delta), 0) FROM app.inventory_movements m WHERE m.business_product_id = s.business_product_id)',
        ));
        $this->fila('stocks con apartado ≠ Σ reservas', 0, $this->v3(
            "SELECT count(*) v FROM app.inventory_stocks s WHERE s.reserved <> (SELECT coalesce(sum(r.quantity), 0) FROM app.inventory_reservations r WHERE r.business_product_id = s.business_product_id AND r.status = 'active')",
        ));
        $this->fila('ventas completadas sin descontar', 0, $this->v3(
            "SELECT count(*) v FROM app.sale_items i JOIN app.sales s ON s.id = i.sale_id WHERE s.status = 'completed' AND i.quantity <> -(SELECT coalesce(sum(m.quantity_delta), 0) FROM app.inventory_movements m WHERE m.sale_item_id = i.id)",
        ));
        $this->fila('turnos de caja abiertos', 0, $this->v3('SELECT count(*) v FROM app.cash_register_sessions WHERE closed_at IS NULL'), 'el de hoy puede quedar abierto',
            $this->v3('SELECT count(*) v FROM app.cash_register_sessions WHERE closed_at IS NULL'));
        $this->fila('promociones aún abiertas por la carga', 0, $this->v3(
            "SELECT count(*) v FROM app.promotions WHERE status = 1 AND start_date IS NULL AND end_date IS NULL AND max_uses IS NULL AND type <> 'none'",
        ), 'si MySQL las tenía así, es su estado real', (float) $this->origen('promotions')->filter(fn ($p) => (int) $p['state'] === 1
            && $p['start_date'] === null && $p['end_date'] === null && $p['max_usos'] === null && $p['tipo'] !== 'ninguno')->count());
        $this->fila('cupos de fiado aún abiertos por la carga', 0, $this->v3('SELECT count(*) v FROM app.store_credits WHERE credit_limit >= 9999999999'));
    }

    private function hallazgos(): void
    {
        $this->titulo('Hallazgos del origen y qué se hizo (migracion.findings)');
        foreach ($this->c->db()->select(
            'SELECT step, entity, kind, count(*) AS n, min(decision) AS decision FROM migracion.findings GROUP BY 1, 2, 3 ORDER BY 1, 2, 3',
        ) as $h) {
            $this->l[] = sprintf('  %-12s %-24s %-28s %5d  %s', $h->step, $h->entity, $h->kind, $h->n, $h->decision);
        }
    }
}
