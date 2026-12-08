<?php

declare(strict_types=1);

namespace App\Models\Business;

use App\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// Manda sobre la semana en su fecha; cerrada sin horas, o abierta con abre < cierra.
/**
 * @property int $id
 * @property int $business_id
 * @property Carbon $exception_date
 * @property bool $is_closed
 * @property string|null $opens_at
 * @property string|null $closes_at
 * @property string|null $reason
 */
class ExcepcionDelHorario extends Model
{
    protected $table = 'business_hour_exceptions';

    public $timestamps = false;

    protected $fillable = ['business_id', 'exception_date', 'is_closed', 'opens_at', 'closes_at', 'reason'];

    protected function casts(): array
    {
        return [
            'exception_date' => 'date',
            'is_closed' => 'boolean',
        ];
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }
}
