<?php

declare(strict_types=1);

namespace App\Models\Chat;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Quién está en la conversación; `role_id` se publica con el número de rol de la app, como antes.
/**
 * @property int $id
 * @property int $chat_id
 * @property int $user_id
 * @property int|null $last_read_message_id
 * @property int|null $last_delivered_message_id
 * @property-read int $participant_id
 */
class ChatParticipant extends Audit
{
    use NombresDeAntes;

    protected $table = 'chat_participants';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'participant_id' => ['id', 'int'],
    ];

    protected $fillable = ['chat_id', 'user_id', 'role_id', 'joined_at'];

    protected $casts = ['joined_at' => 'datetime'];

    public function getRoleIdAttribute(mixed $valor): ?int
    {
        return $valor === null ? null : app(RolesDelUsuario::class)->rolDeLaV3((int) $valor);
    }

    public function setRoleIdAttribute(mixed $valor): void
    {
        $this->attributes['role_id'] = app(RolesDelUsuario::class)->idEnLaV3((int) $valor);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
