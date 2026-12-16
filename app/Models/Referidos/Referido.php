<?php

declare(strict_types=1);

namespace App\Models\Referidos;

use Illuminate\Database\Eloquent\Model;

class Referido extends Model
{
    public const UPDATED_AT = null;

    public const PENDIENTE = 0;

    public const CALIFICADO = 1;

    protected $table = 'referrals';

    protected $fillable = [
        'referrer_user_id', 'referred_user_id', 'code', 'status', 'qualified_sale_id', 'qualified_at',
    ];

    protected $casts = [
        'status' => 'integer',
        'qualified_at' => 'datetime',
    ];
}
