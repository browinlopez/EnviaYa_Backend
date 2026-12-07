<?php

declare(strict_types=1);

namespace App\Models\Business;

use App\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// day_of_week ISO (1 lunes); closes_at 24:00 sigue en la franja de las 00:00 del día siguiente.
/**
 * @property int $id
 * @property int $business_id
 * @property int $day_of_week
 * @property string $opens_at
 * @property string $closes_at
 * @property bool $is_active
 */
class FranjaDelHorario extends Model
{
    protected $table = 'business_hour_intervals';

    public $timestamps = false;

    protected $fillable = ['business_id', 'day_of_week', 'opens_at', 'closes_at', 'is_active'];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'int',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }
}
