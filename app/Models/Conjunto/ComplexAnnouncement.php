<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Un comunicado de la cartelera: a todo el conjunto o a una torre, con vigencia opcional.
class ComplexAnnouncement extends Model
{
    protected $table = 'complex_announcements';

    protected $fillable = [
        'complex_id', 'title', 'body', 'tower_code', 'audience', 'is_important', 'ends_at',
        'recipients_count', 'created_by', 'withdrawn_by', 'withdrawn_at',
    ];

    protected $casts = [
        'is_important' => 'boolean', 'ends_at' => 'datetime', 'withdrawn_at' => 'datetime', 'edited_at' => 'datetime',
        'recipients_count' => 'integer',
    ];
}
