<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $census_id
 * @property string $type
 * @property string $name
 * @property string|null $breed
 */
class ComplexPet extends Model
{
    public const TIPOS = ['perro', 'gato', 'otra'];

    protected $table = 'complex_pets';

    protected $fillable = ['census_id', 'type', 'name', 'breed', 'ended_at'];
}
