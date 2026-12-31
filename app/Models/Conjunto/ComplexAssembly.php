<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Una asamblea citada. No se borra: se cancela, y el motivo queda.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $title
 * @property string $kind
 * @property string $mode
 * @property bool $second_call
 * @property Carbon $starts_at
 * @property string|null $place
 * @property string|null $link
 * @property string $agenda
 * @property string $status
 * @property string|null $quorum_percent
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property string|null $cancel_reason
 * @property Carbon|null $minutes_published_at
 * @property Carbon $created_at
 */
class ComplexAssembly extends Audit
{
    public const TIPOS = ['ordinaria', 'extraordinaria'];

    public const MODOS = ['presencial', 'virtual', 'mixta'];

    public const CITADA = 'citada';

    public const EN_CURSO = 'en_curso';

    public const TERMINADA = 'terminada';

    public const CANCELADA = 'cancelada';

    protected $table = 'complex_assemblies';

    protected $attributes = ['status' => self::CITADA, 'second_call' => false];

    protected $fillable = [
        'complex_id', 'title', 'kind', 'mode', 'second_call', 'starts_at', 'place', 'link', 'agenda', 'status', 'quorum_percent',
        'started_at', 'ended_at', 'cancel_reason', 'minutes_published_at', 'created_by',
    ];

    protected $casts = [
        'second_call' => 'boolean', 'starts_at' => 'datetime', 'started_at' => 'datetime', 'ended_at' => 'datetime', 'minutes_published_at' => 'datetime',
    ];
}
