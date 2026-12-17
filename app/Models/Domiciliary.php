<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Audit\Audit;
use App\Models\Business\VinculoDelDomiciliario;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\OrderGeolocation;
use App\Models\Order\OrdersSales;
use App\Models\Reviews\DomiciliaryReview;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property bool|null $is_available
 * @property string|null $document
 * @property int|null $contract_media_id
 * @property string|null $contract_signed_at
 * @property string|null $contract_city
 * @property string $qualification
 * @property int $status
 * @property int|null $registered_by_business_id
 * @property-read int $domiciliary_id
 * @property int|null $available
 * @property int $state
 * @property int|null $registrado_por_negocio
 */
class Domiciliary extends Audit
{
    use NombresDeAntes;

    protected $table = 'couriers';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'domiciliary_id' => ['id', 'int'],
        'available' => ['is_available', 'bool'],
        'state' => ['status', 'int'],
        'registrado_por_negocio' => ['registered_by_business_id', null],
    ];

    protected $fillable = ['user_id', 'available', 'document',  'qualification', 'state', 'registrado_por_negocio'];

    /*
     * `qualification` es `decimal(3,2)` y PDO de MySQL devuelve DECIMAL como
     * CADENA, mientras SQLite lo devuelve numérico. Sin molde, el tipo de este
     * campo en la respuesta dependía del motor: la suite veía 0 y la app
     * instalada recibía "0.00". El molde lo fija en cadena en los dos, que es
     * lo que ya manda producción, así que la respuesta no cambia.
     */
    protected $casts = [
        'qualification' => 'decimal:2',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return HasMany<DomiciliaryReview, $this> */
    public function reviews(): HasMany
    {
        // Las ocultas por la central no salen en ninguna lectura de la app que pase por aquí.
        return $this->hasMany(DomiciliaryReview::class, 'courier_id')->whereNull('hidden_at');
    }

    /**
     * Las posiciones que ha ido dejando este domiciliario.
     *
     * ESTABA ROTA, y no por poco: faltaba el `use`, asi que
     * `OrderGeolocation::class` se resolvia contra ESTE espacio de nombres y
     * daba `App\Models\OrderGeolocation`, que no existe --la clase vive en
     * `App\Models\Order\`--. Llamarla reventaba con «Class not found».
     *
     * No lo notaba nadie porque no la llama nadie: la torre de control lee
     * `order_geolocation` por `DB::table`. `::class` no comprueba que la
     * clase exista, asi que ni PHP ni Pint dicen nada; lo saco el tipo de
     * retorno, que es justo para lo que se puso.
     *
     * @return HasMany<OrderGeolocation, $this>
     */
    public function geolocation(): HasMany
    {
        return $this->hasMany(OrderGeolocation::class, 'courier_id');
    }

    /** @return BelongsToMany<OrdersSales, $this> */
    public function orders(): BelongsToMany
    {
        // Los que devolvió a la tienda ya no son suyos: los lleva quien los tomó después (ADR-007 §1).
        return $this->belongsToMany(OrdersSales::class, 'delivery_assignments', 'courier_id', 'sale_id')
            ->where(fn ($q) => $q->whereNull('delivery_assignments.end_reason')
                ->orWhere('delivery_assignments.end_reason', '<>', AsignacionDeEntrega::DEVUELTO));
    }

    /** @return BelongsToMany<Business, $this, VinculoDelDomiciliario> */
    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_couriers', 'courier_id', 'business_id')
            ->using(VinculoDelDomiciliario::class)
            ->withPivot('status');
    }
}
