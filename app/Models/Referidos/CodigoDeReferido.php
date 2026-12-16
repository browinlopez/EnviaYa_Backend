<?php

declare(strict_types=1);

namespace App\Models\Referidos;

use Illuminate\Database\Eloquent\Model;

class CodigoDeReferido extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'referral_codes';

    protected $fillable = ['user_id', 'code'];
}
