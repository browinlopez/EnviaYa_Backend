<?php

declare(strict_types=1);

namespace App\Models\Business;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Concerns\NombresDeAntes;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $business_id
 * @property int $user_id
 * @property int|null $address_id
 * @property bool $is_employee
 * @property-read int $busines_id
 */
class BusinessUserAffiliation extends Audit
{
    use NombresDeAntes;

    // Los afiliados viven en `business_customers` (ADR-003); la API sigue diciendo `busines_id`.
    protected $table = 'business_customers';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['busines_id' => ['business_id', 'int']];

    protected $fillable = ['user_id', 'busines_id', 'business_id', 'address_id', 'is_employee'];

    // La fecha es nueva en la V3 y la marca de empleado se publica solo donde se decide (ADR-011).
    protected $hidden = ['created_at', 'is_employee'];

    protected $casts = ['is_employee' => 'boolean'];

    public $timestamps = false;

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
