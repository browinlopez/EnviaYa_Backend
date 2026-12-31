<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $census_id
 * @property int $complex_id
 * @property string $type
 * @property string $plate
 * @property string|null $description
 * @property Carbon|null $reviewed_at
 */
class ComplexVehicle extends Model
{
    public const TIPOS = ['carro', 'moto'];

    protected $table = 'complex_vehicles';

    protected $fillable = ['census_id', 'complex_id', 'type', 'plate', 'description', 'reviewed_at', 'ended_at'];

    protected $casts = ['reviewed_at' => 'datetime'];
}
