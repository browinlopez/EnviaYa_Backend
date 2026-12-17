<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Services\Ajustes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $email
 * @property string $code
 * @property int $status
 * @property string|null $document_type
 * @property string|null $document_number
 * @property string|null $payout_method
 * @property string|null $payout_bank
 * @property string|null $payout_account_type
 * @property string|null $payout_account
 * @property Carbon|null $data_consent_at
 */
class Promoter extends Model
{
    protected $table = 'promoters';

    protected $fillable = [
        'name', 'phone', 'email', 'code', 'status', 'created_by',
        'document_type', 'document_number',
        'payout_method', 'payout_bank', 'payout_account_type', 'payout_account',
        'data_consent_at',
    ];

    protected $casts = ['data_consent_at' => 'datetime'];

    /** Los datos del impulsador tal como los ve el panel. @return array<string, mixed> */
    public function paraElPanel(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'code' => $this->code,
            'status' => (int) $this->status,
            'document_type' => $this->document_type,
            'document_number' => $this->document_number,
            'payout_method' => $this->payout_method,
            'payout_bank' => $this->payout_bank,
            'payout_account_type' => $this->payout_account_type,
            'payout_account' => $this->payout_account,
            'data_consent_at' => $this->data_consent_at?->toIso8601String(),
            // Sin documento o sin cuenta no se le puede hacer la cuenta de cobro ni pagarle.
            'datos_de_pago_completos' => $this->document_number !== null && $this->payout_account !== null,
        ];
    }

    /** @return HasMany<PromoterDownload, $this> */
    public function downloads(): HasMany
    {
        return $this->hasMany(PromoterDownload::class, 'promoter_id');
    }

    /** Un código corto, único y sin caracteres ambiguos (nada de O/0, I/1, L). */
    public static function generarCodigo(): string
    {
        $alfabeto = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        do {
            $sufijo = '';
            for ($i = 0; $i < 6; $i++) {
                $sufijo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
            $code = 'IMP-'.$sufijo;
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /** Atribuye una descarga al impulsador del código, si existe y está activo. */
    public static function atribuir(string $codigo, int $userId): void
    {
        $impulsador = self::where('code', $codigo)->where('status', 1)->first();

        if (! $impulsador) {
            return;
        }

        $impulsador->downloads()->create([
            'user_id' => $userId,
            'amount' => (int) Ajustes::valor('operacion.comision_impulsador'),
        ]);
    }
}
