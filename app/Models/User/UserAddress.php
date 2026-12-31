<?php

declare(strict_types=1);

namespace App\Models\User;

use App\Models\Audit\Audit;
use App\Models\Buyer\ResidentialComplex;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Conjunto\ComplexUnit;
use App\Models\Maps\Alias;
use App\Models\Maps\Country;
use App\Models\Maps\Department;
use App\Models\Maps\Municipality;
use App\Models\User;
use App\Services\Conjuntos\ResidenciaDelVecino;
use App\Services\Conjuntos\UnidadDelConjunto;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * @property int $id
 * @property int $user_id
 * @property string $address
 * @property string|null $street
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $alias_id
 * @property int $status
 * @property bool $is_primary
 * @property int|null $municipality_id
 * @property string|null $name
 * @property int|null $complex_id
 * @property int|null $complex_unit_id
 * @property-read int $address_id
 * @property string|null $tower
 * @property string|null $apartment
 * @property string|null $nombre
 * @property-read ComplexUnit|null $unit
 */
class UserAddress extends Audit
{
    use HasFactory, NombresDeAntes;

    protected $table = 'user_addresses';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'address_id' => ['id', 'int'],
        'state' => ['status', 'int'],
        'nombre' => ['name', null],
    ];

    protected $casts = ['is_primary' => 'boolean'];

    // La torre y el apartamento ya no son texto: salen de la unidad del conjunto (ADR-003).
    protected $appends = ['tower', 'apartment'];

    protected $hidden = ['complex_unit_id', 'unit'];

    /** @var array{tower?: string|null, apartment?: string|null} */
    private array $unidadPorGuardar = [];

    protected $fillable = [
        'user_id',
        'address',
        // Sin esto Eloquent lo descarta en silencio, igual que pasó con
        // `payment_state` en los pedidos.
        'street',
        // Dónde vive de verdad quien está en un conjunto. Antes esto era texto
        // libre dentro de `street`, si acaso, y no se podía filtrar nada.
        'complex_id',
        'tower',
        'apartment',
        'municipality_id',
        'alias_id',
        // El nombre que le da la persona: «Donde mi mamá».
        'nombre',
        'latitude',
        'longitude',
        'state',
    ];

    /** @return BelongsTo<ResidentialComplex, $this> */
    public function complex(): BelongsTo
    {
        return $this->belongsTo(ResidentialComplex::class, 'complex_id');
    }

    /** @return BelongsTo<ComplexUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ComplexUnit::class, 'complex_unit_id');
    }

    public function getTowerAttribute(): ?string
    {
        return array_key_exists('tower', $this->unidadPorGuardar)
            ? $this->unidadPorGuardar['tower']
            : ($this->complex_unit_id ? $this->unit?->tower?->code : null);
    }

    public function setTowerAttribute(mixed $valor): void
    {
        $this->unidadPorGuardar['tower'] = $valor === null ? null : (string) $valor;
    }

    public function getApartmentAttribute(): ?string
    {
        return array_key_exists('apartment', $this->unidadPorGuardar)
            ? $this->unidadPorGuardar['apartment']
            : ($this->complex_unit_id ? $this->unit?->unit_code : null);
    }

    public function setApartmentAttribute(mixed $valor): void
    {
        $this->unidadPorGuardar['apartment'] = $valor === null ? null : (string) $valor;
    }

    protected static function booted(): void
    {
        // La V3 exige la unidad cuando hay conjunto: se busca o se crea con el texto que mandó la app.
        static::saving(function (UserAddress $direccion) {
            if (! $direccion->exists && (int) $direccion->status === 1) {
                // Solo la primera es donde vive; las demás son lugares a donde pide.
                $direccion->is_primary = ! static::where('user_id', $direccion->user_id)->where('status', 1)->exists();
            } elseif ($direccion->is_primary && (int) $direccion->status !== 1) {
                $direccion->is_primary = false;
            }

            if ($direccion->unidadPorGuardar === [] && ! $direccion->isDirty('complex_id')) {
                return;
            }

            $direccion->complex_unit_id = $direccion->complex_id
                ? app(UnidadDelConjunto::class)->buscarOCrear(
                    (int) $direccion->complex_id,
                    $direccion->tower,
                    $direccion->apartment,
                )
                : null;
            $direccion->unidadPorGuardar = [];
            $direccion->unsetRelation('unit');
        });

        // Guardar, mudarse de apartamento o retirar la dirección abre o cierra la residencia.
        static::saved(function (UserAddress $direccion) {
            if ($direccion->wasRecentlyCreated || $direccion->wasChanged(['complex_unit_id', 'status', 'user_id'])) {
                app(ResidenciaDelVecino::class)->sincronizar((int) $direccion->user_id);
            }
        });

        static::deleted(fn (UserAddress $direccion) => app(ResidenciaDelVecino::class)
            ->sincronizar((int) $direccion->user_id));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Municipality, $this> */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class, 'municipality_id', 'id');
    }

    /** @return BelongsTo<Alias, $this> */
    public function alias(): BelongsTo
    {
        return $this->belongsTo(Alias::class, 'alias_id');
    }

    /** @return HasOneThrough<Department, Municipality, $this> */
    public function department(): HasOneThrough
    {
        return $this->hasOneThrough(
            Department::class,
            Municipality::class,
            'id',          // FK de municipality en user_address
            'id',          // FK de department en municipality
            'municipality_id', // Local key en user_address
            'department_id'   // Local key en municipality
        );
    }

    /**
     * EL PAÍS DE UNA DIRECCIÓN. NO FUNCIONA, Y SE DEJA ESCRITO.
     *
     * Su clave local es `department_id` y **`user_address` no tiene esa
     * columna**: solo tiene `municipality_id`. Así que esta relación devuelve
     * `null` siempre, y lo ha hecho desde que se escribió. Comprobado contra
     * los datos de desarrollo: direcciones cuyo municipio es «Barranquilla» y
     * cuyo departamento es «Atlántico» resuelven bien las dos y dan país
     * `null`, habiendo 27 países en la tabla.
     *
     * POR QUÉ NO SE ARREGLA AQUÍ. `PedidoDeLaAppResource` lleva ese `null` al
     * campo `country` de cada dirección de cada pedido, y lo llevan las dos
     * apps publicadas en las tiendas. Hacerlo resolver cambiaría un valor que
     * los clientes reciben como nulo desde siempre, y eso es una decisión de
     * producto, no una corrección de código: no se sabe qué hace la app con
     * un país que de repente llega lleno.
     *
     * Arreglarla es un salto más: `municipality_id → municipalities →
     * department_id → departments → country_id`. Son tres niveles, y
     * `hasOneThrough` solo cubre dos.
     *
     * MIENTRAS TANTO NO SE PRECARGA. Precargarla ejecutaba una consulta por
     * petición que no podía devolver nada, y el campo se rellena con `null`
     * escrito a mano, que es lo mismo que devolvía y se lee como lo que es.
     *
     * @deprecated Devuelve null siempre: ver arriba antes de usarla.
     */
    /** @return HasOneThrough<Country, Department, $this> */
    public function country(): HasOneThrough
    {
        return $this->hasOneThrough(
            Country::class,
            Department::class,
            'id',         // FK de department en municipality
            'id',         // FK de country en department
            'department_id', // Local key en department — NO EXISTE en user_address
            'country_id'     // Local key en country
        );
    }

    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }
}
