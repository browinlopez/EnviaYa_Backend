<?php

declare(strict_types=1);

namespace App\Models\Buyer;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $reason
 * @property int|null $granted_sale_id
 * @property int|null $used_sale_id
 * @property Carbon|null $expires_at
 * @property int $status
 */
class DeliveryCredit extends Model
{
    protected $table = 'delivery_credits';

    public $timestamps = true;

    protected $fillable = [
        'user_id',
        'reason',
        'granted_sale_id',
        'used_sale_id',
        'used_at',
        'expires_at',
        'status',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'status' => 'integer',
    ];
}
