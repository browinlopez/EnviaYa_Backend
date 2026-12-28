<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Domiciliary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// ADR-009 §2: el corte se aprueba con sus ventas y cada giro va aparte en `payouts`, hasta el tope.
/**
 * @property int $id
 * @property string $type
 * @property int|null $business_id
 * @property int|null $courier_id
 * @property string $status
 * @property float|string $net_payable
 * @property float|string $carried_in
 * @property int|null $carried_from_id
 * @property float|string|null $cash_balance
 * @property float|string|null $cash_charged
 * @property float|string $returns_total
 * @property string|null $notes
 */
class Settlement extends Audit
{
    protected $table = 'settlements';

    public const BORRADOR = 0;

    public const APROBADA = 1;

    public const PAGADA = 2;

    public const ANULADA = 3;

    public const ESTADOS = [self::BORRADOR, self::APROBADA, self::PAGADA, self::ANULADA];

    // La API sigue diciendo `domiciliary`; la V3, `courier`.
    public const TIPOS = ['business' => 'business', 'domiciliary' => 'courier'];

    public const CANALES_DE_GIRO = ['transferencia' => 'bank_transfer', 'nequi' => 'nequi'];

    protected $fillable = [
        'type', 'business_id', 'courier_id', 'period_start', 'period_end', 'gross', 'delivery_fees', 'discounts',
        'platform_fee', 'credit_sales', 'carried_in', 'carried_from_id', 'net_payable', 'status', 'approved_at',
        'notes', 'created_by', 'cash_balance', 'cash_charged', 'returns_total',
    ];

    protected $casts = [
        'business_id' => 'integer',
        'courier_id' => 'integer',
        'period_start' => 'date',
        'period_end' => 'date',
        'gross' => 'decimal:2',
        'delivery_fees' => 'decimal:2',
        'discounts' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'credit_sales' => 'decimal:2',
        'carried_in' => 'decimal:2',
        'carried_from_id' => 'integer',
        'net_payable' => 'decimal:2',
        'cash_balance' => 'decimal:2',
        'cash_charged' => 'decimal:2',
        'approved_at' => 'datetime',
        'created_by' => 'integer',
    ];

    /** @return HasMany<SettlementItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SettlementItem::class, 'settlement_id');
    }

    /** @return HasMany<Payout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class, 'settlement_id')->orderBy('id');
    }

    /** @return HasMany<SettlementAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(SettlementAdjustment::class, 'settlement_id')->orderBy('id');
    }

    // Suma de los ajustes vivos; viaja dentro de `carried_in` para que el tope de la V3 siga cuadrando.
    public function ajustes(): float
    {
        return round((float) ($this->attributes['ajustes']
            ?? DB::table('settlement_adjustments')->where('settlement_id', $this->id)->whereNull('voided_at')->sum('amount')), 2);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'id');
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id', 'id');
    }

    // Lo que el panel leía como columnas de MySQL, calculado de los giros, las ventas y las entregas.
    /** @param Builder<Settlement> $query */
    public function scopeConCuentas(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('settlements.*');
        }

        $pos = "(SELECT s.channel FROM sales s WHERE s.id = si.sale_id) = 'pos'";

        return $query
            ->selectSub(DB::table('payouts')->where('status', 'paid')->whereColumn('settlement_id', 'settlements.id')
                ->selectRaw('COALESCE(SUM(amount), 0)'), 'pagado')
            ->selectSub(DB::table('payouts')->where('status', 'paid')->whereColumn('settlement_id', 'settlements.id')
                ->orderByDesc('id')->limit(1)->select('provider_reference'), 'referencia')
            ->selectSub(DB::table('payouts')->where('status', 'paid')->whereColumn('settlement_id', 'settlements.id')
                ->selectRaw('MAX(paid_at)'), 'ultimo_giro_at')
            ->selectSub(DB::table('settlement_items as si')->whereColumn('si.settlement_id', 'settlements.id')
                ->whereRaw("NOT {$pos}")->selectRaw('COUNT(*)'), 'pedidos')
            ->selectSub(DB::table('settlement_items as si')->whereColumn('si.settlement_id', 'settlements.id')
                ->whereRaw($pos)->selectRaw('COALESCE(SUM(si.net), 0)'), 'por_qr')
            ->selectSub(DB::table('cash_deposits')->whereColumn('settlement_id', 'settlements.id')
                ->selectRaw('COALESCE(SUM(amount), 0)'), 'en_mostrador')
            ->selectSub(DB::table('settlement_adjustments')->whereColumn('settlement_id', 'settlements.id')
                ->whereNull('voided_at')->selectRaw('COALESCE(SUM(amount), 0)'), 'ajustes')
            ->selectSub(DB::table('settlements as origen')->whereColumn('origen.id', 'settlements.carried_from_id')
                ->select('origen.net_payable'), 'arrastre_de_origen')
            ->selectSub(self::descuentosDeLaPlataforma(true), 'bono_bienvenida')
            ->selectSub(self::descuentosDeLaPlataforma(false), 'otros_de_la_plataforma');
    }

    // Lo que puso VeciPa'Ya en los pedidos: informativo, a la tienda se le liquida el precio entero.
    private static function descuentosDeLaPlataforma(bool $bienvenida): \Illuminate\Database\Query\Builder
    {
        return DB::table('settlement_items as si')->join('sale_discounts as d', 'd.sale_id', '=', 'si.sale_id')
            ->whereColumn('si.settlement_id', 'settlements.id')->where('d.funding_source', 'platform')
            ->where('d.type', $bienvenida ? '=' : '<>', 'welcome')->selectRaw('COALESCE(SUM(d.amount), 0)');
    }

    // Lo que se arrastró del corte en rojo anterior: su neto, tal como quedó al generarlo.
    private function arrastrado(): float
    {
        if ($this->carried_from_id === null) {
            return 0.0;
        }

        return round((float) (array_key_exists('arrastre_de_origen', $this->attributes)
            ? $this->attributes['arrastre_de_origen']
            : DB::table('settlements')->where('id', $this->carried_from_id)->value('net_payable')), 2);
    }

    // Desde el #218 el efectivo de los recogidos va restado dentro de `carried_in`; es lo que sobra.
    public function cobradoEnTienda(float $mostrador): float
    {
        if ($this->type !== 'business') {
            return 0.0;
        }

        $visible = (float) $this->carried_in + $mostrador - $this->ajustes();

        // Un corte de antes del #218 no lo restaba: da 0 y el detalle sigue cuadrando con su neto.
        return max(0.0, round($this->arrastrado() - $visible, 2));
    }

    public function pagado(): float
    {
        return round((float) ($this->attributes['pagado']
            ?? DB::table('payouts')->where('settlement_id', $this->id)->where('status', 'paid')->sum('amount')), 2);
    }

    public function pendiente(): float
    {
        return round((float) $this->net_payable - $this->pagado(), 2);
    }

    // El número de antes: el giro completo es «pagada»; un corte en rojo aprobado se queda en 1.
    public function estadoDeAntes(): int
    {
        return match (true) {
            $this->status === 'cancelled' => self::ANULADA,
            $this->status === 'draft' => self::BORRADOR,
            (float) $this->net_payable > 0 && $this->pendiente() <= 0 => self::PAGADA,
            default => self::APROBADA,
        };
    }

    public function editable(): bool
    {
        return $this->status === 'draft';
    }

    /** @return array<string, mixed> */
    public function toArray()
    {
        $v3 = parent::toArray();
        // Sin `conCuentas` también se suma: si faltara, el cobrado en tienda se tragaría el mostrador.
        $mostrador = round((float) ($this->attributes['en_mostrador']
            ?? DB::table('cash_deposits')->where('settlement_id', $this->id)->sum('amount')), 2);
        $pagada = $this->estadoDeAntes() === self::PAGADA;
        $enTienda = $this->cobradoEnTienda($mostrador);
        $datos = [
            'id' => $this->id,
            'type' => array_search($this->type, self::TIPOS, true) ?: $this->type,
            'business_id' => $this->business_id,
            'domiciliary_id' => $this->courier_id,
            'period_start' => $v3['period_start'] ?? null,
            'period_end' => $v3['period_end'] ?? null,
            'orders_count' => (int) ($this->attributes['pedidos'] ?? 0),
            'gross' => $v3['gross'] ?? null,
            'delivery_fees' => $v3['delivery_fees'] ?? null,
            'discounts' => $v3['discounts'] ?? null,
            'platform_fee' => $v3['platform_fee'] ?? null,
            'net_payable' => $v3['net_payable'] ?? null,
            'state' => $this->estadoDeAntes(),
            'approved_at' => $v3['approved_at'] ?? null,
            'paid_at' => $pagada ? $this->serializeDate(Carbon::parse((string) $this->attributes['ultimo_giro_at'])) : null,
            'payment_reference' => $this->attributes['referencia'] ?? null,
            'notes' => $this->notes,
            'created_by' => $this->created_by,
            'created_at' => $v3['created_at'] ?? null,
            'updated_at' => $v3['updated_at'] ?? null,
            'credit_sales' => $v3['credit_sales'] ?? null,
            // En la V3 lo entregado en el mostrador viaja dentro del arrastre (el tope lo exige así).
            'carried_in' => number_format((float) $this->carried_in + $mostrador + $enTienda + (float) $this->cash_charged - $this->ajustes(), 2, '.', ''),
            'carried_from_id' => $this->carried_from_id,
            'counter_cash' => number_format($mostrador, 2, '.', ''),
            // Renglón propio: neto = renglones + carried_in − counter_cash − cobrado_en_tienda + ajustes.
            'cobrado_en_tienda' => number_format($enTienda, 2, '.', ''),
            'cobrado_en_tienda_texto' => 'Cobrado en la tienda (recogidos)',
            'counter_qr' => number_format((float) ($this->attributes['por_qr'] ?? 0), 2, '.', ''),
            'cash_balance' => $v3['cash_balance'] ?? null,
            'cash_charged' => $v3['cash_charged'] ?? null,
            // Lo que suman las comisiones de los pedidos: la V3 guarda neto = renglones + arrastre.
            'courier_fees' => $this->type === 'courier'
                ? number_format((float) $this->net_payable - (float) $this->carried_in, 2, '.', '') : null,
            'paid' => number_format($this->pagado(), 2, '.', ''),
            'outstanding' => number_format($this->pendiente(), 2, '.', ''),
            'adjustments_total' => number_format($this->ajustes(), 2, '.', ''),
            // Lo que el corte restó por devoluciones: en los renglones y como ajuste si llegaron tarde.
            'returns_total' => number_format((float) ($this->attributes['returns_total'] ?? 0), 2, '.', ''),
            'welcome_bonus' => number_format((float) ($this->attributes['bono_bienvenida'] ?? 0), 2, '.', ''),
            'platform_discounts' => number_format((float) ($this->attributes['otros_de_la_plataforma'] ?? 0), 2, '.', ''),
        ];

        foreach (['business_name', 'domiciliary_name', 'items', 'payouts', 'adjustments'] as $extra) {
            if (array_key_exists($extra, $v3)) {
                $datos[$extra] = $v3[$extra];
            }
        }

        return $datos;
    }
}
