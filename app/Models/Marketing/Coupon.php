<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Models\Concerns\NombresDeAntes;
use App\Models\Concerns\SeRetira;
use App\Models\Order\DescuentoDeLaVenta;
use App\Support\FiltroDeFechas;
use App\Support\Pesos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as Consulta;
use Illuminate\Support\Facades\DB;

// Código de descuento; sus usos salen de `sale_discounts` de las ventas que cuentan (ADR-009).
/**
 * @property int $id
 * @property string $type
 * @property int|null $business_id
 * @property int|null $advertiser_id
 * @property int|null $max_uses
 * @property int|null $max_uses_per_user
 * @property-read int $uses_count
 */
class Coupon extends Model
{
    use NombresDeAntes, SeRetira;

    /*
     * Los tres tipos.
     *
     * `percent` y `fixed` rebajan el SUBTOTAL DE PRODUCTOS. `free_shipping`
     * rebaja el DOMICILIO, y por eso no lo interpreta `descuentoPara()` sino
     * `PoliticaDeDomicilio`: son dos bolsillos distintos, y mezclarlos fue
     * justo lo que se evitó desde el principio.
     */
    public const TIPO_PORCENTAJE = 'percent';

    public const TIPO_FIJO = 'fixed';

    public const TIPO_ENVIO_GRATIS = 'free_shipping';

    public const TIPOS = [self::TIPO_PORCENTAJE, self::TIPO_FIJO, self::TIPO_ENVIO_GRATIS];

    protected $table = 'coupons';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['state' => ['status', 'int']];

    protected $fillable = [
        'code',
        'description',
        'type',
        'value',
        'max_discount',
        'min_order',
        'max_uses',
        'max_uses_per_user',
        'business_id',
        'category_id',
        'advertiser_id',
        'starts_at',
        'ends_at',
        'state',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'max_discount' => 'decimal:2',
        'min_order' => 'decimal:2',
        'max_uses' => 'integer',
        'max_uses_per_user' => 'integer',
        'business_id' => 'integer',
        'category_id' => 'integer',
        'advertiser_id' => 'integer',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'status' => 'integer',
    ];

    /**
     * El código siempre en mayúsculas y sin espacios.
     *
     * Se normaliza al escribir y no al leer para que el índice único de la
     * columna sirva de verdad: si entraran "verano25" y "VERANO25" serían dos
     * filas distintas y el mismo código daría dos descuentos.
     */
    public function setCodeAttribute($valor): void
    {
        $this->attributes['code'] = strtoupper(trim((string) $valor));
    }

    /** @return HasMany<DescuentoDeLaVenta, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(DescuentoDeLaVenta::class, 'coupon_id');
    }

    // Una consulta para toda la lista del panel, con la misma cuenta que `v_coupon_usage`.
    /** @param  Builder<Coupon>  $q */
    public function scopeConUsos(Builder $q): void
    {
        $q->addSelect($q->qualifyColumn('*'))
            ->selectSub(self::usosDe()->whereColumn('d.coupon_id', 'coupons.id'), 'uses_count');
    }

    public function getUsesCountAttribute(mixed $valor): int
    {
        if ($valor !== null || ! $this->exists) {
            return (int) $valor;
        }

        return (int) self::usosDe()->where('d.coupon_id', $this->id)->value('usos');
    }

    // Lo que ya gastó esta persona: el mismo tope por usuario que revisa `guard_sale_discount`.
    public function usosDelUsuario(int $userId): int
    {
        return (int) self::usosDe()->join('buyers as b', 'b.id', '=', 's.buyer_id')
            ->where('d.coupon_id', $this->id)->where('b.user_id', $userId)->value('usos');
    }

    private static function usosDe(): Consulta
    {
        return DescuentoDeLaVenta::soloLasQueCuentan(
            DB::table('sale_discounts as d')->join('sales as s', 's.id', '=', 'd.sale_id')
        )->selectRaw('count(*) as usos');
    }

    // El envío gratis no deja fila en `sale_discounts` (rebaja el domicilio): con tope no se cuenta.
    public function sinComoContarse(): bool
    {
        return $this->type === self::TIPO_ENVIO_GRATIS && ($this->max_uses !== null || $this->max_uses_per_user !== null);
    }

    /** @return BelongsTo<Advertiser, $this> */
    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class, 'advertiser_id');
    }

    /**
     * Columnas calificadas: el listado del panel une `business` y `category`,
     * y ambas tienen `state`. Sin calificar, la consulta es ambigua en MySQL.
     */
    public function scopeVigente(Builder $q): Builder
    {
        $hoy = now()->toDateString();

        $q = $q->where($q->qualifyColumn('status'), 1);

        // Como rangos: ver `FiltroDeFechas`.
        $q = FiltroDeFechas::hasta($q, $q->qualifyColumn('starts_at'), $hoy);

        return FiltroDeFechas::desde($q, $q->qualifyColumn('ends_at'), $hoy);
    }

    /** ¿Se agotó el cupo global? */
    public function agotado(): bool
    {
        return $this->max_uses !== null && $this->uses_count >= $this->max_uses;
    }

    /**
     * Descuento que aplica a un subtotal dado, ya con el tope respetado.
     *
     * Nunca devuelve más que el propio subtotal: un fijo de 10.000 sobre un
     * pedido de 8.000 dejaría el total en negativo y el cobro fallaría después,
     * lejos de acá y sin explicación.
     */
    public function descuentoPara(float $subtotal): float
    {
        // El envío gratis no rebaja productos: su efecto está en el domicilio
        // y lo aplica PoliticaDeDomicilio. Sin esta salida, un cupón de envío
        // gratis con `value` en 0 devolvería 0 igual, pero por accidente.
        if ($this->type === self::TIPO_ENVIO_GRATIS) {
            return 0.0;
        }

        $bruto = $this->type === self::TIPO_PORCENTAJE
            ? $subtotal * ((float) $this->value / 100)
            : (float) $this->value;

        if ($this->max_discount !== null) {
            $bruto = min($bruto, (float) $this->max_discount);
        }

        // Se redondea lo que paga el cliente, no el descuento: los dos quedan al 100.
        return (float) Pesos::rebaja($subtotal, $bruto);
    }
}
