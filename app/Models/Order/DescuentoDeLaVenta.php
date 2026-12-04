<?php

declare(strict_types=1);

namespace App\Models\Order;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Consulta;

// El descuento ya calculado al pedir (`sale_discounts`); cupones y promociones son de mercadeo.
/**
 * @property int $id
 * @property int $sale_id
 * @property int|null $coupon_id
 * @property int|null $promotion_id
 * @property string $type
 * @property string $amount
 */
class DescuentoDeLaVenta extends Model
{
    protected $table = 'sale_discounts';

    public const UPDATED_AT = null;

    protected $fillable = [
        'sale_id', 'business_id', 'coupon_id', 'promotion_id', 'type', 'amount', 'funding_source', 'reason',
        'approved_by', 'advertiser_id',
    ];

    protected $casts = ['amount' => 'decimal:2'];

    // El plazo de `guard_sale_discount` (migración 000023): un QR sin pagar no aparta para siempre.
    public const MINUTOS_QUE_APARTA_EL_COBRO = 60;

    // Igual que `guard_sale_discount`: el borrador que espera a Bold aparta el uso; el fallido no.
    public static function soloLasQueCuentan(Consulta $q, string $venta = 's'): Consulta
    {
        $desde = now()->subMinutes(self::MINUTOS_QUE_APARTA_EL_COBRO);

        return $q->where(fn (Consulta $w) => $w->whereIn("{$venta}.status", ['pending', 'confirmed', 'completed'])
            ->orWhere(fn (Consulta $b) => $b->where("{$venta}.status", 'draft')->whereExists(
                fn (Consulta $p) => $p->selectRaw('1')->from('payments as pu')->whereColumn('pu.sale_id', "{$venta}.id")
                    ->where(fn (Consulta $e) => $e->where('pu.status', 'succeeded')
                        ->orWhere(fn (Consulta $v) => $v->where('pu.status', 'pending')->where('pu.created_at', '>', $desde)))
            )));
    }
}
