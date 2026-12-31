<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// Un aviso para una persona, en `notifications` V3 con los nombres que la app ya lee.
/**
 * @property int $id
 * @property int $user_id
 * @property-read int $notification_id
 * @property bool|null $read
 * @property Carbon|null $attended_at
 * @property string|null $attended_as
 */
class Notification extends Model
{
    use NombresDeAntes;

    protected $table = 'notifications';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'notification_id' => ['id', 'int'],
        'tipo' => ['type', null],
        'datos' => ['data', null],
        'read' => ['is_read', 'boolean'],
        'date' => ['notified_at', null],
        'state' => ['status', 'int'],
    ];

    protected $fillable = [
        'user_id', 'tipo', 'message', 'datos', 'read', 'date', 'state',
        'type', 'data', 'is_read', 'notified_at', 'status', 'attended_at', 'attended_as',
    ];

    protected $casts = [
        'data' => 'array',
        'is_read' => 'boolean',
        'notified_at' => 'datetime',
        'attended_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
