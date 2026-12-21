<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Models\Comercial\Prospect;
use App\Services\Ajustes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
        'data_consent_at', 'user_id', 'monthly_goal',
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
            'user_id' => $this->user_id,
            'tiene_acceso' => $this->user_id !== null,
            'monthly_goal' => $this->monthly_goal,
            'meta' => $this->meta(),
            // Sin documento o sin cuenta no se le puede hacer la cuenta de cobro ni pagarle.
            'datos_de_pago_completos' => $this->document_number !== null && $this->payout_account !== null,
        ];
    }

    // La suya si se la pusieron; si no, la general de Ajustes. 0 = sin meta.
    public function meta(): int
    {
        return $this->monthly_goal ?? (int) Ajustes::valor('comercial.meta_impulsador_mes');
    }

    /** @return HasMany<PromoterDownload, $this> */
    public function downloads(): HasMany
    {
        return $this->hasMany(PromoterDownload::class, 'promoter_id');
    }

    /** IMP1, IMP2…: el siguiente número libre, corto para dictarlo y escribirlo. */
    /** @return HasMany<Prospect, $this> */
    public function prospectos(): HasMany
    {
        return $this->hasMany(Prospect::class, 'promoter_id');
    }

    public static function generarCodigo(): string
    {
        $ultimo = (int) self::query()->where('code', '~', '^IMP[0-9]+$')
            ->max(DB::raw('CAST(SUBSTRING(code FROM 4) AS INTEGER)'));

        do {
            $code = 'IMP'.++$ultimo;
        } while (self::where('code', $code)->exists());

        return $code;
    }

    // Se escribe como sea («imp 1», «IMP-1»): cuenta lo mismo que IMP1.
    public static function normalizar(?string $codigo): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/', '', (string) $codigo));
    }

    /** Atribuye una descarga al impulsador del código, si existe y está activo. */
    public static function atribuir(string $codigo, int $userId): void
    {
        $limpio = self::normalizar($codigo);
        $impulsador = self::where('status', 1)
            ->whereRaw("UPPER(REPLACE(code, '-', '')) = ?", [$limpio])->first();

        if (! $impulsador) {
            return;
        }

        // Un comprador se paga una sola vez: el índice único descarta la segunda sin tumbar el registro.
        DB::table('promoter_downloads')->insertOrIgnore([
            'promoter_id' => $impulsador->id,
            'user_id' => $userId,
            'amount' => (int) Ajustes::valor('operacion.comision_impulsador'),
            'via' => 'codigo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
