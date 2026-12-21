<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Un corte de pago al impulsador: congela sus descargas y los datos de pago del día del corte.
class PromoterPayout extends Model
{
    protected $table = 'promoter_payouts';

    public const ESTADOS = ['pendiente', 'pagado', 'anulado'];

    protected $fillable = [
        'promoter_id', 'period_from', 'period_to', 'downloads_count', 'total', 'status',
        'document_type', 'document_number', 'payout_method', 'payout_bank', 'payout_account_type', 'payout_account',
        'created_by', 'paid_by', 'paid_at', 'payment_reference', 'cancelled_by', 'cancelled_at',
    ];

    protected $casts = [
        'period_from' => 'date:Y-m-d',
        'period_to' => 'date:Y-m-d',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<Promoter, $this> */
    public function promoter(): BelongsTo
    {
        return $this->belongsTo(Promoter::class, 'promoter_id');
    }

    /** @return HasMany<PromoterDownload, $this> */
    public function downloads(): HasMany
    {
        return $this->hasMany(PromoterDownload::class, 'payout_id');
    }
}
