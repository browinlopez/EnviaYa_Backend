<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// El historial de la preorden (`preorder_events`): quién la creó, ajustó, confirmó, canceló o pagó.
/**
 * @property int $id
 * @property int $preorder_id
 * @property int|null $user_id
 * @property string $action
 * @property array<string, mixed>|null $before_data
 * @property array<string, mixed>|null $after_data
 * @property Carbon|null $created_at
 */
class PreordenEvento extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'preorder_events';

    protected $fillable = ['preorder_id', 'user_id', 'action', 'before_data', 'after_data'];

    protected $casts = [
        'before_data' => 'array',
        'after_data' => 'array',
    ];
}
