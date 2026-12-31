<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Cómo se le paga al conjunto. Un cambio de cuenta queda en la auditoría.
/**
 * @property int $complex_id
 * @property string|null $bank
 * @property string|null $account_type
 * @property string|null $account_number
 * @property string|null $holder_name
 * @property string|null $holder_id
 * @property string|null $pay_key
 * @property string|null $pay_url
 * @property string|null $instructions
 * @property int|null $due_day
 */
class ComplexPaymentSetting extends Audit
{
    public const TIPOS = ['ahorros', 'corriente'];

    // A dónde llega la plata: cambiar cualquiera avisa a todos los administradores.
    public const DE_LA_CUENTA = ['bank', 'account_type', 'account_number', 'holder_name', 'holder_id', 'pay_key', 'pay_url'];

    protected $table = 'complex_payment_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', ...self::DE_LA_CUENTA, 'instructions', 'due_day'];

    protected $casts = ['due_day' => 'integer'];

    public static function de(int $complexId): self
    {
        return self::find($complexId) ?? new self(['complex_id' => $complexId]);
    }

    /** @return array<string, mixed> */
    public function ficha(): array
    {
        return collect([...self::DE_LA_CUENTA, 'instructions', 'due_day'])->mapWithKeys(fn (string $k) => [$k => $this->getAttribute($k)])->all();
    }

    public function dicenComoPagar(): bool
    {
        return $this->account_number !== null || $this->pay_key !== null || $this->pay_url !== null || $this->instructions !== null;
    }
}
