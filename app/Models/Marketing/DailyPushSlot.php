<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $send_time
 * @property bool $is_active
 * @property Carbon|null $last_programmed_on
 * @property int|null $last_message_id
 */
class DailyPushSlot extends Audit
{
    protected $table = 'daily_push_slots';

    protected $fillable = ['send_time', 'is_active', 'updated_by'];

    protected $casts = [
        'is_active' => 'boolean',
        'last_programmed_on' => 'date',
        'last_message_id' => 'integer',
        'position' => 'integer',
    ];

    /** @return HasMany<DailyPushMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(DailyPushMessage::class, 'slot_id')->orderBy('id');
    }
}
