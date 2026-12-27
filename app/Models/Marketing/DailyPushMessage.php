<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Models\Audit\Audit;

/**
 * @property int $id
 * @property int $slot_id
 * @property string $title
 * @property string $body
 * @property bool $is_active
 */
class DailyPushMessage extends Audit
{
    protected $table = 'daily_push_messages';

    protected $fillable = ['slot_id', 'title', 'body', 'is_active', 'created_by'];

    protected $casts = ['is_active' => 'boolean', 'slot_id' => 'integer'];
}
