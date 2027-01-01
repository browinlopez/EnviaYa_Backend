<?php

declare(strict_types=1);

namespace App\Models\Order;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use App\Models\Operacion\CashMovement;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\User\UserAddress;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\PagoEnLinea;
use App\Services\PinDeEntrega;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Facades\DB;

// La venta V3 (`sales` + su entrega) leída con las claves de `orderssales` (ADR-005).
/**
 * @property int $id
 * @property int $business_id
 * @property int|null $buyer_id
 * @property int|null $created_by
 * @property string $channel
 * @property string $fulfillment_type
 * @property string $status
 * @property string $subtotal
 * @property string $delivery_fee
 * @property string $discount
 * @property string $total
 * @property string $courier_fee
 * @property string $platform_fee
 * @property string $delivery_subsidy
 * @property bool $same_complex_delivery
 * @property bool $is_employee_purchase
 * @property int|null $cash_register_session_id
 * @property Carbon|null $created_at
 * @property Carbon|null $accepted_at
 * @property int|null $accepted_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property int|null $cancelled_by
 * @property-read int $orderSales_id
 * @property-read int $busines_id
 * @property-read string $domicilio
 * @property-read string $domiciliary_fee
 * @property-read int $state
 * @property-read bool $pickup
 * @property-read bool $is_scheduled
 * @property-read Carbon|null $sale_date
 * @property-read Carbon|null $delivery_date
 * @property-read Carbon|null $pickup_time
 * @property-read Carbon|null $dispatched_at
 * @property-read Carbon|null $ready_at
 * @property-read Carbon|null $llego_at
 * @property-read int|null $promised_minutes
 * @property-read string|null $route_polyline
 * @property-read Carbon|null $route_traced_at
 * @property-read Carbon|null $recordado_at
 * @property-read Carbon|null $recordado_15_at
 * @property float|string|null $cash_due
 * @property string $currency
 * @property-read string|null $cash_received
 * @property-read string|null $change_given
 * @property-read int|null $forms_id
 * @property-read int|null $coupon_id
 * @property-read int|null $methods_id
 * @property-read string $payment_state
 * @property-read string|null $cash_tendered
 * @property-read float $pagado_con_saldo
 * @property-read float $por_cobrar
 * @property-read int $weighing_state
 * @property-read int|null $domiciliary_id
 * @property-read int|null $address_id
 * @property-read string|null $pin_entrega
 * @property-read int $pin_intentos
 * @property-read EntregaDeLaVenta|null $entrega
 * @property-read DireccionDeLaVenta|null $direccion
 * @property-read Payment|null $pago
 * @property-read Payment|null $payments
 * @property-read Business|null $business
 * @property-read Buyer|null $buyer
 * @property-read Domiciliary|null $domiciliary
 * @property-read UserAddress|null $address
 * @property-read Collection<int, OrdersSalesDetail> $details
 */
class OrdersSales extends Audit
{
    use NombresDeAntes;

    protected $table = 'sales';

    public $timestamps = true;

    // El PIN es la prueba de que el domiciliario estuvo frente al comprador: no viaja solo.
    protected $hidden = ['pin_entrega', 'pin_intentos', 'is_employee_purchase'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'orderSales_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'domicilio' => ['delivery_fee', null],
        'domiciliary_fee' => ['courier_fee', null],
    ];

    protected $fillable = [
        'business_id', 'complex_id', 'buyer_id', 'created_by', 'channel', 'fulfillment_type', 'status', 'currency',
        'subtotal', 'delivery_fee', 'discount', 'tax_total', 'courier_fee', 'platform_fee', 'complex_fee',
        'delivery_subsidy', 'same_complex_delivery', 'cash_register_session_id', 'accepted_at', 'accepted_by', 'confirmed_at', 'completed_at',
        'cancelled_at', 'cancellation_reason', 'cancelled_by', 'is_employee_purchase',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'delivery_fee' => 'decimal:2',
        'courier_fee' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'complex_fee' => 'decimal:2',
        'delivery_subsidy' => 'decimal:2',
        'same_complex_delivery' => 'boolean',
        'is_employee_purchase' => 'boolean',
        'tax_total' => 'decimal:2',
        'accepted_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    // La respuesta cruda (`orders/update`) seguía trayendo estas claves de `orderssales`.
    protected $appends = [
        'state', 'sale_date', 'pickup', 'is_scheduled', 'delivery_date', 'pickup_time', 'dispatched_at',
        'ready_at', 'llego_at', 'promised_minutes', 'methods_id', 'payment_state', 'weighing_state',
        'domiciliary_id', 'address_id', 'cash_tendered', 'has_review',
    ];

    // Sin la entrega y el pago no se sabe el estado ni el medio: viajan siempre con la venta.
    protected $with = ['entrega', 'pago'];

    public const NUEVO = 1;

    public const PREPARANDO = 2;

    public const EN_CAMINO = 3;

    public const ENTREGADO = 4;

    public const CANCELADO = 5;

    public const DEVOLVIENDO = 6;

    public const ESTADOS = [
        self::NUEVO, self::PREPARANDO, self::EN_CAMINO, self::ENTREGADO, self::CANCELADO, self::DEVOLVIENDO,
    ];

    public const DESTINOS_AL_MOVER = [self::PREPARANDO, self::EN_CAMINO, self::ENTREGADO];

    public const ACTIVOS = [self::NUEVO, self::PREPARANDO, self::EN_CAMINO, self::DEVOLVIENDO];

    public const SIN_PESAJE = 0;

    public const POR_PESAR = 1;

    public const PESADO = 2;

    public const ESPERANDO_PAGO = 'pending_online';

    public const A_CREDITO = 'store_credit';

    public const PAGO_RECHAZADO = 'rejected';

    public const SIN_PAGO = [self::ESPERANDO_PAGO, self::PAGO_RECHAZADO];

    // Los pedidos de la app y del chat; el mostrador (`pos`) se cuenta aparte, como antes.
    public const CANALES_DE_PEDIDO = ['app', 'chat'];

    // ADR-005 §1, en SQL: necesita la entrega unida como `f` (ver `scopeConEntrega`).
    public const ESTADO_SQL = "CASE WHEN sales.status = 'cancelled' THEN 5"
        ." WHEN sales.status = 'completed' OR f.status = 'fulfilled' THEN 4"
        ." WHEN sales.status IN ('draft', 'pending') AND sales.accepted_at IS NULL THEN 1"
        ." WHEN sales.status IN ('draft', 'pending') THEN 2"
        ." WHEN f.status = 'failed' THEN 6"
        ." WHEN f.status IN ('dispatched', 'arrived') THEN 3 ELSE 2 END";

    // Regla del dueño (2026-12-04): la recogida con hora también es un programado.
    public const PROGRAMADO_SQL = "(sales.fulfillment_type IN ('delivery', 'pickup') AND f.scheduled_at IS NOT NULL)";

    public const FECHA_DE_ENTREGA_SQL = 'COALESCE(f.fulfilled_at, CASE WHEN '.self::PROGRAMADO_SQL.' THEN f.scheduled_at END)';

    public function minutosDeCocina(): int
    {
        return (int) DB::table('sale_items as d')
            ->join('restaurant_products as r', 'r.product_id', '=', 'd.product_id')
            ->where('d.sale_id', $this->id)
            ->max('r.preparation_minutes');
    }

    // El intento de pago que el cliente reemplazó pasa de borrador a cancelado: nunca fue un pedido.
    public const NUNCA_FUE_PEDIDO_SQL = 'NOT EXISTS (SELECT 1 FROM sale_status_history h WHERE h.sale_id = sales.id'
        ." AND h.previous_status = 'draft' AND h.status = 'cancelled')";

    /** @param Builder<OrdersSales> $query */
    public function scopeConfirmados(Builder $query): Builder
    {
        return $query->whereIn('sales.channel', self::CANALES_DE_PEDIDO)->sinBorrador();
    }

    // ADR-006 hecho 3: el borrador que espera a Bold no existe para la tienda ni para el vecino.
    /** @param Builder<OrdersSales> $query */
    public function scopeSinBorrador(Builder $query): Builder
    {
        return $query->where('sales.status', '!=', 'draft')->whereRaw(self::NUNCA_FUE_PEDIDO_SQL);
    }

    // La entrega unida como `f`, una sola vez, para filtrar por estado o por fechas en SQL.
    /** @param Builder<OrdersSales> $query */
    public function scopeConEntrega(Builder $query): Builder
    {
        foreach ($query->getQuery()->joins ?? [] as $join) {
            if ($join->table === 'sale_fulfillments as f') {
                return $query;
            }
        }

        if ($query->getQuery()->columns === null) {
            $query->select('sales.*');
        }

        return $query->leftJoin('sale_fulfillments as f', 'f.sale_id', '=', 'sales.id');
    }

    /**
     * @param  Builder<OrdersSales>  $query
     * @param  int|list<int>  $estados
     */
    public function scopeEnEstado(Builder $query, int|array $estados): Builder
    {
        $estados = array_values(array_map('intval', (array) $estados));
        $marcas = implode(', ', array_fill(0, count($estados), '?'));

        return $query->conEntrega()->whereRaw('('.self::ESTADO_SQL.") IN ({$marcas})", $estados);
    }

    /** @param Builder<OrdersSales> $query */
    public function scopeFueraDeEstado(Builder $query, int $estado): Builder
    {
        return $query->conEntrega()->whereRaw('('.self::ESTADO_SQL.') <> ?', [$estado]);
    }

    // ADR-006 §2: el pedido con pasarela queda en `draft` hasta que Bold confirma el cobro.
    public function esperandoPago(): bool
    {
        return ($this->attributes['status'] ?? null) === 'draft';
    }

    // ADR-005 §1: el número de antes sale de la venta y de su entrega.
    public function getStateAttribute(): int
    {
        $venta = (string) ($this->attributes['status'] ?? 'pending');
        $entrega = $this->entrega?->status;

        return match (true) {
            $venta === 'cancelled' => self::CANCELADO,
            $venta === 'completed' || $entrega === 'fulfilled' => self::ENTREGADO,
            in_array($venta, ['draft', 'pending'], true) => $this->accepted_at === null ? self::NUEVO : self::PREPARANDO,
            $entrega === 'failed' => self::DEVOLVIENDO,
            in_array($entrega, ['dispatched', 'arrived'], true) => self::EN_CAMINO,
            default => self::PREPARANDO,
        };
    }

    public function getSaleDateAttribute(): ?Carbon
    {
        return $this->created_at;
    }

    public function getPickupAttribute(): bool
    {
        return ($this->attributes['fulfillment_type'] ?? null) === 'pickup';
    }

    public function getIsScheduledAttribute(): bool
    {
        return in_array($this->attributes['fulfillment_type'] ?? null, ['delivery', 'pickup'], true)
            && $this->entrega?->scheduled_at !== null;
    }

    public function getDeliveryDateAttribute(): ?Carbon
    {
        return $this->entrega->fulfilled_at ?? ($this->is_scheduled ? $this->entrega?->scheduled_at : null);
    }

    public function getPickupTimeAttribute(): ?Carbon
    {
        return $this->pickup ? $this->entrega?->scheduled_at : null;
    }

    public function getDispatchedAtAttribute(): ?Carbon
    {
        return $this->entrega?->dispatched_at;
    }

    public function getReadyAtAttribute(): ?Carbon
    {
        return $this->entrega?->ready_at;
    }

    public function getLlegoAtAttribute(): ?Carbon
    {
        return $this->entrega?->arrived_at;
    }

    public function getPromisedMinutesAttribute(): ?int
    {
        return $this->entrega?->promised_minutes;
    }

    public function getRoutePolylineAttribute(): ?string
    {
        return $this->entrega?->route_polyline;
    }

    public function getRouteTracedAtAttribute(): ?Carbon
    {
        return $this->entrega?->route_traced_at;
    }

    public function getRecordadoAtAttribute(): ?Carbon
    {
        return $this->entrega?->reminded_at;
    }

    public function getRecordado15AtAttribute(): ?Carbon
    {
        return $this->entrega?->reminded_15_at;
    }

    // Lo que el domiciliario quedó debiendo: el recaudo en efectivo de esta venta (`cash_movements`).
    public function getCashDueAttribute(): float|string|null
    {
        $recaudo = $this->relationLoaded('recaudo')
            ? $this->recaudo?->amount
            : DB::table('cash_movements')->where('sale_id', $this->id)->where('type', 'collection')->value('amount');

        return $recaudo === null ? null : number_format((float) $recaudo, 2, '.', '');
    }

    public function getFormsIdAttribute(): ?int
    {
        return $this->pago?->payment_form_id;
    }

    public function getMethodsIdAttribute(): ?int
    {
        return $this->pago?->payment_method_id;
    }

    // Lo que decía `payment_state`: fiado, pasarela que espera a Bold o efectivo por cobrar.
    public function getPaymentStateAttribute(): string
    {
        $pago = $this->pago;

        return match (true) {
            $this->methods_id === CreditoDeTienda::METODO => self::A_CREDITO,
            $pago?->status === 'succeeded' => 'paid',
            $pago?->status === 'failed' => self::PAGO_RECHAZADO,
            // El datáfono también se espera: la app del domiciliario dice «no entregues» hasta que pague.
            $pago?->payment_intent_id !== null || $this->esperandoPago()
                || (int) $pago?->payment_method_id === PagoEnLinea::DATAFONO => self::ESPERANDO_PAGO,
            default => 'pending_cash',
        };
    }

    public function getCashTenderedAttribute(): ?string
    {
        $pago = $this->pago;

        return $pago?->cash_tendered === null ? null : number_format((float) $pago->cash_tendered, 2, '.', '');
    }

    public function getCashReceivedAttribute(): ?string
    {
        return $this->pago?->status === 'succeeded' ? $this->cash_tendered : null;
    }

    public function getChangeGivenAttribute(): ?string
    {
        $recibido = $this->cash_received;

        return $recibido === null ? null : number_format((float) $recibido - (float) $this->total, 2, '.', '');
    }

    // Lo que se vende al peso por cantidad se pesa; lo pedido por valor ya tiene su precio.
    public function getWeighingStateAttribute(): int
    {
        $lineas = $this->relationLoaded('details')
            ? $this->details->filter(fn (OrdersSalesDetail $d) => $d->porPesar())
            : $this->details()->whereNotNull('requested_by_unit')->where('requested_by_unit', 'cantidad')->get();

        if ($lineas->isEmpty()) {
            return self::SIN_PESAJE;
        }

        return $lineas->contains(fn (OrdersSalesDetail $d) => $d->weighed_at === null) ? self::POR_PESAR : self::PESADO;
    }

    public function getDomiciliaryIdAttribute(): ?int
    {
        return $this->domiciliary?->id;
    }

    public function getAddressIdAttribute(): ?int
    {
        $id = $this->direccion?->user_address_id;

        return $id === null ? null : (int) $id;
    }

    public function getPinEntregaAttribute(): ?string
    {
        return $this->entrega?->delivery_pin_hash === null ? null : PinDeEntrega::de((int) $this->id);
    }

    public function getPinIntentosAttribute(): int
    {
        return (int) ($this->entrega->pin_attempts ?? 0);
    }

    // Lo pone `precargarResenas` para que el historial no consulte pedido por pedido.
    public ?bool $resenaPrecargada = null;

    public function getHasReviewAttribute(): int
    {
        if ($this->resenaPrecargada !== null) {
            return $this->resenaPrecargada ? 1 : 0;
        }

        return $this->exists && self::conResena([(int) $this->getKey()]) !== [] ? 1 : 0;
    }

    /** @param  iterable<self>  $pedidos */
    public static function precargarResenas(iterable $pedidos): void
    {
        $pedidos = collect($pedidos);
        $con = array_flip(self::conResena($pedidos->map(fn (self $p) => (int) $p->getKey())->all()));
        $pedidos->each(fn (self $p) => $p->resenaPrecargada = isset($con[(int) $p->getKey()]));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function conResena(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('business_reviews')->whereIn('sale_id', $ids)->select('sale_id')
            ->union(DB::table('courier_reviews')->whereIn('sale_id', $ids)->select('sale_id'))
            ->pluck('sale_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function getCouponIdAttribute(): ?int
    {
        $id = $this->descuentos()->whereNotNull('coupon_id')->value('coupon_id');

        return $id === null ? null : (int) $id;
    }

    public function getDeliveryMinutesAttribute(): ?int
    {
        if ($this->state !== self::ENTREGADO || ! $this->dispatched_at || ! $this->delivery_date) {
            return null;
        }

        $minutos = (int) $this->dispatched_at->diffInMinutes($this->delivery_date);

        return $minutos >= 0 ? $minutos : null;
    }

    public function getOnTimeAttribute(): ?bool
    {
        $minutos = $this->delivery_minutes;

        return $minutos === null || ! $this->promised_minutes ? null : $minutos <= $this->promised_minutes;
    }

    public function getDelayMinutesAttribute(): ?int
    {
        $minutos = $this->delivery_minutes;

        return $minutos === null || ! $this->promised_minutes ? null : max(0, $minutos - $this->promised_minutes);
    }

    public function getChangeDueAttribute(): ?float
    {
        if ($this->cash_tendered === null) {
            return null;
        }

        // Con saldo a favor el cambio sale de lo que falta por cobrar, no del total.
        $cambio = round((float) $this->cash_tendered - (float) ($this->pago->amount ?? $this->total), 2);

        return $cambio > 0 ? $cambio : null;
    }

    /** @return HasOne<EntregaDeLaVenta, $this> */
    public function entrega(): HasOne
    {
        return $this->hasOne(EntregaDeLaVenta::class, 'sale_id');
    }

    /** @return HasOne<DireccionDeLaVenta, $this> */
    public function direccion(): HasOne
    {
        return $this->hasOne(DireccionDeLaVenta::class, 'sale_id');
    }

    /** @return HasOne<Payment, $this> */
    public function pago(): HasOne
    {
        // La forma de pago real, no el último intento: ver `Payment::vigenteSql`.
        return $this->hasOne(Payment::class, 'sale_id')->whereRaw('payments.id = '.Payment::vigenteSql('payments.sale_id'));
    }

    // Lo que el cliente pagó con su saldo a favor al pedir; sin precargar, se consulta.
    public function getPagadoConSaldoAttribute(): float
    {
        $pago = $this->relationLoaded('pagoConSaldo') ? $this->pagoConSaldo : $this->pagoConSaldo()->first();

        return round((float) ($pago->amount ?? 0), 2);
    }

    // Lo que el domiciliario o la tienda cobran en la puerta: el efectivo pendiente, ya sin el saldo.
    public function getPorCobrarAttribute(): float
    {
        $pago = $this->pago;

        return $pago !== null && $pago->status === 'pending' && in_array((int) $pago->payment_method_id, PagoEnLinea::CONTRA_ENTREGA, true)
            ? round((float) $pago->amount, 2) : 0.0;
    }

    // Contra qué se compara el «paga con»: lo que falta en efectivo o, sin eso, el total de siempre.
    public function aCobrarEnLaPuerta(): float
    {
        return $this->por_cobrar > 0 ? $this->por_cobrar : round((float) $this->total, 2);
    }

    /** @return HasOne<Payment, $this> */
    public function pagoConSaldo(): HasOne
    {
        return $this->hasOne(Payment::class, 'sale_id')->where('payment_method_id', SaldoAFavor::METODO)->where('status', 'succeeded');
    }

    // El pago vigente ya cobrado: con saldo y efectivo, el saldo no hace ver pagado lo que falta.
    /** @return HasOne<Payment, $this> */
    public function payments(): HasOne
    {
        return $this->hasOne(Payment::class, 'sale_id')->where('status', 'succeeded')
            ->whereRaw('payments.id = '.Payment::vigenteSql('payments.sale_id'));
    }

    /** @return HasOne<CashMovement, $this> */
    public function recaudo(): HasOne
    {
        return $this->hasOne(CashMovement::class, 'sale_id')->where('type', CashMovement::RECAUDO);
    }

    /** @return HasMany<PaymentIntent, $this> */
    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class, 'sale_id');
    }

    /** @return BelongsTo<Buyer, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'buyer_id');
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return HasMany<AsignacionDeEntrega, $this> */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionDeEntrega::class, 'sale_id');
    }

    // El domiciliario es el de la asignación más reciente de la entrega.
    /** @return HasOneThrough<Domiciliary, AsignacionDeEntrega, $this> */
    public function domiciliary(): HasOneThrough
    {
        // Devuelto a la tienda, el pedido queda sin domiciliario hasta que otro lo tome (ADR-007 §1).
        return $this->hasOneThrough(Domiciliary::class, AsignacionDeEntrega::class, 'sale_id', 'id', 'id', 'courier_id')
            ->where(fn ($q) => $q->whereNull('delivery_assignments.end_reason')
                ->orWhere('delivery_assignments.end_reason', '<>', AsignacionDeEntrega::DEVUELTO))
            ->orderByDesc('delivery_assignments.id');
    }

    /** @param Builder<OrdersSales> $query */
    public function scopeQueLleva(Builder $query, int $domiciliarioId): Builder
    {
        return $query->whereHas('asignaciones', fn ($q) => $q->noDevuelta()->where('courier_id', $domiciliarioId));
    }

    /** @return HasMany<OrdersSalesDetail, $this> */
    public function details(): HasMany
    {
        return $this->hasMany(OrdersSalesDetail::class, 'sale_id')->orderBy('id');
    }

    /** @return HasMany<DescuentoDeLaVenta, $this> */
    public function descuentos(): HasMany
    {
        return $this->hasMany(DescuentoDeLaVenta::class, 'sale_id');
    }

    /** @return HasMany<DescuentoDeLaVenta, $this> */
    public function promotions(): HasMany
    {
        return $this->hasMany(DescuentoDeLaVenta::class, 'sale_id')->where('type', 'promotion');
    }

    // La dirección guardada de la que salió la copia de la venta; la API publica su `address_id`.
    /** @return HasOneThrough<UserAddress, DireccionDeLaVenta, $this> */
    public function address(): HasOneThrough
    {
        return $this->hasOneThrough(UserAddress::class, DireccionDeLaVenta::class, 'sale_id', 'id', 'id', 'user_address_id');
    }
}
