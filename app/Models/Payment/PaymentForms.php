<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $name
 * @property int $status
 */
class PaymentForms extends Audit
{
    use NombresDeAntes;

    protected $table = 'payment_forms';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'forms_id' => ['id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = ['name', 'status'];

    protected $hidden = ['code'];

    /** @return BelongsToMany<PaymentMethods, $this> */
    public function methods(): BelongsToMany
    {
        return $this->belongsToMany(PaymentMethods::class, 'payment_method_forms', 'payment_form_id', 'payment_method_id');
    }
}
