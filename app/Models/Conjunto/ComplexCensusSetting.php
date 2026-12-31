<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Cuántos carros, motos y mascotas admite el conjunto por apartamento.
/**
 * @property int $complex_id
 * @property int $max_cars
 * @property int $max_motorcycles
 * @property int $max_pets
 */
class ComplexCensusSetting extends Model
{
    protected $table = 'complex_census_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'max_cars', 'max_motorcycles', 'max_pets'];

    protected $attributes = ['max_cars' => 10, 'max_motorcycles' => 10, 'max_pets' => 10];

    protected $casts = ['max_cars' => 'integer', 'max_motorcycles' => 'integer', 'max_pets' => 'integer'];
}
