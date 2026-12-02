<?php

declare(strict_types=1);

namespace App\Models\Maps;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\User\UserAddress;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string|null $name
 * @property-read int $alias_id
 */
class Alias extends Audit
{
    use HasFactory;
    use NombresDeAntes;

    protected $table = 'address_aliases';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['alias_id' => ['id', 'int']];

    protected $fillable = [
        'name',
    ];

    // RelaciÃ³n con las direcciones de usuarios
    /** @return HasMany<UserAddress, $this> */
    public function userAddresses(): HasMany
    {
        return $this->hasMany(UserAddress::class, 'alias_id');
    }
}
