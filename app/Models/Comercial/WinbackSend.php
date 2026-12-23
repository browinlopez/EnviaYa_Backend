<?php

declare(strict_types=1);

namespace App\Models\Comercial;

use Illuminate\Database\Eloquent\Model;

// Cupón mandado a quien dejó de comprar: sirve de tope (uno cada 30 días) y para medir si volvió.
class WinbackSend extends Model
{
    protected $table = 'winback_sends';

    public $timestamps = false;

    protected $fillable = ['user_id', 'coupon_id', 'coupon_code', 'inactive_days', 'sent_by', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];
}
