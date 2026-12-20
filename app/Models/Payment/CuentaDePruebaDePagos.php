<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;

// Las cuentas que ven un medio en «Solo cuentas de prueba». Queda en la auditoría quién la agregó.
class CuentaDePruebaDePagos extends Audit
{
    protected $table = 'payment_test_accounts';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'added_by'];
}
