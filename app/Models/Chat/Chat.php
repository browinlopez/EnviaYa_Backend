<?php

declare(strict_types=1);

namespace App\Models\Chat;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// La conversación V3 (`chats`) con las claves de antes; de ella cuelgan las preórdenes.
/**
 * @property int $id
 * @property string $type
 * @property int|null $business_id
 * @property-read int $chat_id
 * @property-read int|null $busines_id
 */
class Chat extends Audit
{
    use NombresDeAntes;

    protected $table = 'chats';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'chat_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
    ];

    protected $fillable = ['type', 'business_id', 'busines_id'];

    protected $casts = ['created_at' => 'datetime'];

    /** @return BelongsTo<Business, $this> */
    public function negocio(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return HasMany<ChatParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(ChatParticipant::class, 'chat_id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'chat_id')->orderBy('id');
    }
}
