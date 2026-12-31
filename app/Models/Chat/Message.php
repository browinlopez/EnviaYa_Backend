<?php

declare(strict_types=1);

namespace App\Models\Chat;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Un mensaje V3; si es tarjeta de preorden, la verdad está en `preorders` (ADR-005 §4).
/**
 * @property int $id
 * @property int $chat_id
 * @property int $user_id
 * @property string $content
 * @property string|null $client_key
 * @property int|null $reply_to_message_id
 * @property-read Message|null $citado
 * @property-read int $message_id
 */
class Message extends Audit
{
    use NombresDeAntes;

    protected $table = 'messages';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'message_id' => ['id', 'int'],
    ];

    protected $fillable = ['chat_id', 'user_id', 'role_id', 'content', 'created_at', 'client_key', 'reply_to_message_id'];

    protected $casts = ['created_at' => 'datetime'];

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

    /** @return BelongsTo<self, $this> */
    public function citado(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }

    /** @return BelongsTo<Chat, $this> */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(Chat::class, 'chat_id');
    }
}
