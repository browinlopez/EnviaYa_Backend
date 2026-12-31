<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// Lo que un apartamento declara: si es dueño o arrienda, sus vehículos y sus mascotas.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $tenure
 * @property string $status
 * @property Carbon $submitted_at
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property Carbon|null $owner_verified_at
 * @property Collection<int, ComplexVehicle> $vehiculos
 * @property Collection<int, ComplexPet> $mascotas
 */
class ComplexCensus extends Model
{
    public const PROPIETARIO = 'propietario';

    public const ARRENDATARIO = 'arrendatario';

    public const POR_REVISAR = 'por_revisar';

    public const REVISADO = 'revisado';

    public const POR_CORREGIR = 'por_corregir';

    protected $table = 'complex_censuses';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'tenure', 'status', 'submitted_by', 'submitted_at',
        'reviewed_by', 'reviewed_at', 'review_note', 'owner_verified_at', 'ended_at',
    ];

    protected $casts = ['submitted_at' => 'datetime', 'reviewed_at' => 'datetime', 'owner_verified_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return HasMany<ComplexVehicle, $this> */
    public function vehiculos(): HasMany
    {
        return $this->hasMany(ComplexVehicle::class, 'census_id')->whereNull('ended_at')->orderBy('id');
    }

    /** @return HasMany<ComplexPet, $this> */
    public function mascotas(): HasMany
    {
        return $this->hasMany(ComplexPet::class, 'census_id')->whereNull('ended_at')->orderBy('id');
    }
}
