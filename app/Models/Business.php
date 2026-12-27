<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Audit\Audit;
use App\Models\Business\CategoryBusiness;
use App\Models\Business\ExcepcionDelHorario;
use App\Models\Business\FranjaDelHorario;
use App\Models\Business\VinculoDelDomiciliario;
use App\Models\Business\VinculoDelDueno;
use App\Models\Buyer\ResidentialComplex;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Maps\Municipality;
use App\Models\Order\OrdersSales;
use App\Models\Owner\Owner;
use App\Models\Product\OfertaEnLaTienda;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Models\Reviews\BusinessReview;
use App\Services\Negocios\HorarioDelNegocio;
use App\Services\Negocios\OrganizacionDelNegocio;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// Anotado entero: Larastan no ve los moldes de casts() ni las columnas de la tabla V3.
/**
 * @property int|null $complex_id
 * @property Carbon|null $accepting_until
 * @property Carbon|null $accepting_changed_at
 * @property bool $recibiendo_ahora
 * @property-read bool $interruptor_encendido
 * @property-read bool $abierto_por_horario
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $address
 * @property string $qualification
 * @property string|null $logo
 * @property string|null $description
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $municipality_id
 * @property string|null $max_courier_cash
 * @property string|null $credit_debt_cap
 * @property string $timezone
 * @property string $currency
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $organization_id
 * @property int|null $business_category_id
 * @property bool $is_active
 * @property bool $is_accepting_orders
 * @property-read int $busines_id
 * @property int|null $type
 * @property int $state
 * @property bool $accepting_orders
 * @property string|null $NIT
 * @property string|null $razonSocial_DCD
 * @property string $approval_status
 * @property int|null $approval_reviewed_by
 * @property Carbon|null $approval_reviewed_at
 * @property string|null $approval_rejection_reason
 * @property-read Organization|null $organization
 */
class Business extends Audit
{
    use NombresDeAntes;

    protected $table = 'businesses';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'busines_id' => ['id', 'int'],
        'type' => ['business_category_id', 'int'],
        // Se escribe como booleano y la API lo sigue leyendo 0/1, como el tinyint de MySQL.
        'state' => ['is_active', 'bool'],
        'accepting_orders' => ['is_accepting_orders', 'boolean'],
    ];

    // La razón social y el NIT viven en la organización (ADR-003); la API los sigue leyendo aquí.
    protected $with = ['organization'];

    protected $appends = ['NIT', 'razonSocial_DCD'];

    // La aprobación es de la central: la forma que lee la app no cambia (la congeló la reseña).
    protected $hidden = [
        'organization_id', 'timezone', 'currency', 'organization',
        'approval_status', 'approval_reviewed_by', 'approval_reviewed_at', 'approval_rejection_reason',
        // Sale traducido como `vende_con_inventario` donde hace falta: no cambia las respuestas de antes.
        'sells_with_inventory',
        // Va con nombre solo donde se usa (ficha del panel, Mi negocio): no cambia la forma de antes.
        'complex_id',
    ];

    public const PENDIENTE = 'pendiente';

    public const APROBADO = 'aprobado';

    public const RECHAZADO = 'rechazado';

    /** @var array{legal_name?: string|null, tax_id?: string|null} */
    private array $organizacionPorGuardar = [];

    /*
     * Ahora sí lleva `created_at` / `updated_at`.
     *
     * Estaba en `false` porque la tabla no tenía las columnas, y sin ellas no
     * se podía responder desde cuándo existe cada registro — que es la mitad
     * de lo que pregunta cualquier reporte de crecimiento.
     *
     * La base también las rellena por su cuenta (`DEFAULT CURRENT_TIMESTAMP`),
     * porque el proyecto inserta tanto por Eloquent como por el constructor de
     * consultas y sólo uno de los dos caminos pasa por aquí.
     */
    public $timestamps = true;

    protected $fillable = [
        'name',
        'phone',
        'address',
        'description',
        'latitude',
        'longitude',
        'qualification',
        'razonSocial_DCD',
        'municipality_id',
        'NIT',
        'logo',
        'type',
        'state',
        /*
         * Cuánto efectivo deja que un domiciliario lleve encima. Sin esto en
         * `fillable`, `fill()` lo descartaba EN SILENCIO: el tendero guardaba
         * el tope, la pantalla decía «actualizado» y la columna seguía nula.
         */
        'max_courier_cash',
        /*
         * Tope de crédito de la tienda: cuánto puede fiar entre todos sus
         * clientes y cuánta deuda puede arrastrar con la plataforma. Lo pone
         * el equipo, nunca el tendero. Ver `CreditoDeTienda`.
         */
        'credit_debt_cap',
        /*
         * «Recibiendo pedidos»: la pausa del mostrador. Es del tendero y dura
         * lo que dure el motivo (se acabó el gas, se quedó solo). NO es
         * `state`, que es el alta y la baja de la plataforma y el tendero no
         * puede tocar. Ver la migración `recibiendo_pedidos_en_business`.
         */
        'accepting_orders',
        'accepting_changed_at',
        // Hasta cuándo dura la pausa. Nula = sin hora, la enciende él.
        'accepting_until',
        // El conjunto donde queda la tienda: sus vecinos pagan el domicilio del mismo conjunto.
        'complex_id',
    ];

    protected function casts(): array
    {
        return [
            // Sin esto llega como "1"/"0" y el panel pinta un interruptor
            // encendido con la cadena "0", que es verdadera en JavaScript.
            'is_accepting_orders' => 'boolean',
            'is_active' => 'boolean',
            'accepting_changed_at' => 'datetime',
            'accepting_until' => 'datetime',
            'approval_reviewed_at' => 'datetime',

            /*
             * `qualification` es `decimal(3,2)`: MySQL la devuelve como cadena
             * y SQLite como número, así que sin molde el tipo del campo en la
             * respuesta dependía del motor. Queda en cadena en los dos, que es
             * lo que ya recibe la app en producción.
             */
            'qualification' => 'decimal:2',
        ];
    }

    /**
     * ¿ESTÁ RECIBIENDO PEDIDOS AHORA?
     *
     * Es la única respuesta buena a esa pregunta, y hay tres sitios que la
     * hacen: el escaparate, la ficha y la creación del pedido. La columna sola
     * no sirve, porque una pausa «hasta las 3» sigue valiendo 0 a las 4.
     *
     * Se calcula al leer y no con una tarea programada que vaya encendiendo
     * tiendas: así es correcta siempre, y a la misma hora para todos. Ver la
     * migración `pausa_con_hora_de_vuelta`.
     */
    public function getRecibiendoAhoraAttribute(): bool
    {
        return $this->interruptor_encendido && $this->abierto_por_horario;
    }

    // `pausa` si la apagó el dueño, `horario` si está fuera de hora; así la app sabe qué decir.
    public function motivoCerrado(): ?string
    {
        if ($this->recibiendo_ahora) {
            return null;
        }

        return $this->interruptor_encendido ? 'horario' : 'pausa';
    }

    // Solo la pausa del mostrador: se arregla distinto que el horario y el panel dice cuál fue.
    public function getInterruptorEncendidoAttribute(): bool
    {
        if ($this->accepting_orders) {
            return true;
        }

        return $this->accepting_until !== null && $this->accepting_until->isPast();
    }

    // Si `scopeConAbierto` ya lo trajo de la base llega como argumento y no se consulta nada.
    public function getAbiertoPorHorarioAttribute(mixed $deLaConsulta = null): bool
    {
        if ($deLaConsulta !== null) {
            // Según el driver llega `t`/`f`, y `(bool) 'f'` es verdadero.
            return ! in_array($deLaConsulta, [false, 0, '0', 'f', 'false'], true);
        }

        return app(HorarioDelNegocio::class)->abiertoAhora($this);
    }

    // Lo mismo que `recibiendoAhora` en SQL; HorarioDeLaTiendaTest compara las dos respuestas.
    public function scopeRecibiendo($query)
    {
        return $query->where(function ($q) {
            $q->where('is_accepting_orders', true)
                ->orWhere(function ($q2) {
                    $q2->whereNotNull('accepting_until')
                        ->where('accepting_until', '<=', now());
                });
        })->whereRaw(...HorarioDelNegocio::sqlDeAbierto());
    }

    // Sin `tabla.*` el selectRaw reemplazaría el `select *` y el negocio saldría sin columnas.
    public function scopeConAbierto($query)
    {
        [$sql, $ataduras] = HorarioDelNegocio::sqlDeAbierto();

        if (empty($query->getQuery()->columns)) {
            $query->addSelect($query->getModel()->getTable().'.*');
        }

        return $query->selectRaw($sql.' as abierto_por_horario', $ataduras);
    }

    /** @return HasMany<FranjaDelHorario, $this> */
    public function franjasDelHorario(): HasMany
    {
        return $this->hasMany(FranjaDelHorario::class, 'business_id');
    }

    /** @return HasMany<ExcepcionDelHorario, $this> */
    public function excepcionesDelHorario(): HasMany
    {
        return $this->hasMany(ExcepcionDelHorario::class, 'business_id');
    }

    /** @return BelongsToMany<Owner, $this, VinculoDelDueno> */
    public function owners(): BelongsToMany
    {
        return $this->belongsToMany(Owner::class, 'business_owners', 'business_id', 'owner_id')
            ->using(VinculoDelDueno::class)
            ->withPivot('status');
    }

    /** @return BelongsTo<ResidentialComplex, $this> */
    public function conjunto(): BelongsTo
    {
        return $this->belongsTo(ResidentialComplex::class, 'complex_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function getNITAttribute(): ?string
    {
        return $this->organization?->tax_id;
    }

    public function setNITAttribute(mixed $valor): void
    {
        $this->organizacionPorGuardar['tax_id'] = self::textoONulo($valor);
    }

    // Sin razón social la organización toma el nombre del negocio; la API la sigue viendo vacía.
    public function getRazonSocialDCDAttribute(): ?string
    {
        $legal = $this->organization?->legal_name;

        return $legal === null || $legal === $this->name ? null : $legal;
    }

    public function setRazonSocialDCDAttribute(mixed $valor): void
    {
        $this->organizacionPorGuardar['legal_name'] = self::textoONulo($valor);
    }

    /** @return array{legal_name?: string|null, tax_id?: string|null} */
    public function organizacionPorGuardar(): array
    {
        return $this->organizacionPorGuardar;
    }

    public function olvidarOrganizacionPorGuardar(): void
    {
        $this->organizacionPorGuardar = [];
    }

    protected static function booted(): void
    {
        // Todo negocio V3 exige su organización: se crea o se corrige antes de guardar el negocio.
        static::saving(fn (Business $negocio) => app(OrganizacionDelNegocio::class)->preparar($negocio));
    }

    private static function textoONulo(mixed $valor): ?string
    {
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /** @return BelongsTo<Municipality, $this> */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class, 'municipality_id', 'id');
    }

    // El surtido activo con el saldo vendible de la vista: `pivot->amount` sale de ahí (ADR-004 §5).
    /** @return BelongsToMany<Product, $this, OfertaEnLaTienda> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'business_products', 'business_id', 'product_id')
            ->using(OfertaEnLaTienda::class)
            ->withPivot([
                'id', 'price', 'qualification', 'sale_unit', 'display_unit', 'min_qty', 'step_qty',
                'allows_value_based_sale', 'category_id', 'unit_cost', 'is_active', 'min_stock',
            ])
            ->wherePivot('is_active', true)
            ->leftJoin('v_inventory_availability as existencias', 'existencias.business_product_id', '=', 'business_products.id')
            ->select('products.*')
            ->addSelect('existencias.sellable_available as pivot_disponible');
    }

    /** @return HasMany<OrdersSales, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(OrdersSales::class, 'business_id', 'id');
    }

    /** @return HasMany<BusinessReview, $this> */
    public function reviews(): HasMany
    {
        // Las ocultas por la central no salen en ninguna lectura de la app que pase por aquí.
        return $this->hasMany(BusinessReview::class, 'business_id')->whereNull('hidden_at');
    }

    /** @return HasMany<ProductBusiness, $this> */
    public function productBusinesses(): HasMany
    {
        return $this->hasMany(ProductBusiness::class, 'business_id');
    }

    // Solo los vínculos vivos: uno desvinculado no debe seguir en la torre, el despacho ni el efectivo.
    /** @return BelongsToMany<Domiciliary, $this, VinculoDelDomiciliario> */
    public function domiciliaries(): BelongsToMany
    {
        return $this->belongsToMany(Domiciliary::class, 'business_couriers', 'business_id', 'courier_id')
            ->using(VinculoDelDomiciliario::class)
            ->withPivot('status')
            ->wherePivot('status', 1);
    }

    /** @return BelongsToMany<User, $this> */
    public function usersWhoFavorite(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'business_user_favorites', 'business_id', 'user_id');
    }

    /** @return BelongsTo<CategoryBusiness, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CategoryBusiness::class, 'business_category_id');

    }
}
