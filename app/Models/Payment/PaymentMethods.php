<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// Los medios conservan sus ids de MySQL (la app manda `methods_id`); `code` es nuevo y no sale.
/**
 * @property int $id
 * @property string $name
 * @property int $status
 * @property string $code
 */
class PaymentMethods extends Audit
{
    use NombresDeAntes;

    protected $table = 'payment_methods';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'methods_id' => ['id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = ['name', 'status'];

    protected $hidden = ['code'];

    // La V3 no guarda logo del medio: la respuesta lo seguía trayendo, vacío.
    protected $appends = ['logo'];

    public function getLogoAttribute(): ?string
    {
        return null;
    }

    /** @return BelongsToMany<PaymentForms, $this> */
    public function forms(): BelongsToMany
    {
        return $this->belongsToMany(PaymentForms::class, 'payment_method_forms', 'payment_method_id', 'payment_form_id');
    }
}
