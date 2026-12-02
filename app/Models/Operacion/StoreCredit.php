<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Business;
use App\Models\Concerns\NombresDeAntes;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// El cupo de fiado de un comprador en una tienda; lo usado sale de `v_store_credit_balances`.
/**
 * @property int $id
 * @property int $business_id
 * @property int $user_id
 * @property string $credit_limit
 * @property int|null $created_by
 * @property-read int $busines_id
 */
class StoreCredit extends Model
{
    use NombresDeAntes;

    protected $table = 'store_credits';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['busines_id' => ['business_id', 'int']];

    protected $fillable = ['business_id', 'user_id', 'credit_limit', 'created_by'];

    protected $casts = [
        'business_id' => 'integer',
        'user_id' => 'integer',
        'credit_limit' => 'decimal:2',
    ];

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

    /** @return HasMany<StoreCreditMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StoreCreditMovement::class, 'store_credit_id');
    }
}
