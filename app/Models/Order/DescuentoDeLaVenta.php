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

    // ADR-009 hecho 40: la tienda carga solo con lo que ella paga, no con lo de la plataforma.
    public const DE_LA_TIENDA_SQL = "COALESCE((SELECT SUM(d.amount) FROM sale_discounts d WHERE d.sale_id = sales.id AND d.funding_source = 'business'), 0)";

    public const FUENTES = ['business', 'platform', 'advertiser'];

    public static function pagadoPorSql(string $fuente, string $venta): string
    {
        if (! in_array($fuente, self::FUENTES, true)) {
            throw new \InvalidArgumentException("Fuente de descuento desconocida: {$fuente}");
        }

        return "COALESCE((SELECT SUM(d.amount) FROM sale_discounts d WHERE d.sale_id = {$venta} AND d.funding_source = '{$fuente}'), 0)";
    }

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

    // ADR-009 hecho 40: el anunciante gana a la tienda; un cupón sin dueño lo paga la plataforma.
    public static function quienPagaElCupon(?int $anunciante, ?int $negocio): string
    {
        return $anunciante ? 'advertiser' : ($negocio ? 'business' : 'platform');
    }
}
