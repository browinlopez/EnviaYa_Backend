<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;

// El historial de la preorden (`preorder_events`): quién la creó, ajustó, confirmó, canceló o pagó.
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
