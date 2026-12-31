<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Un comunicado que sale solo: una vez, cada semana o cada mes.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $title
 * @property string $body
 * @property string $audience
 * @property string|null $tower_code
 * @property bool $is_important
 * @property string $frequency
 * @property int $day_of_month
 * @property int|null $lasts_days
 * @property Carbon $due_at
 * @property Carbon $next_at
 * @property Carbon|null $ends_on
 * @property string $status
 * @property Carbon|null $last_sent_at
 * @property string|null $last_note
 * @property int|null $created_by
 */
class ComplexScheduledNotice extends Audit
{
    public const UNA_VEZ = 'una_vez';

    public const SEMANAL = 'semanal';

    public const MENSUAL = 'mensual';

    public const FRECUENCIAS = [self::UNA_VEZ, self::SEMANAL, self::MENSUAL];

    public const ACTIVO = 'activo';

    public const PAUSADO = 'pausado';

    public const TERMINADO = 'terminado';

    public const CANCELADO = 'cancelado';

    public const EN_PIE = [self::ACTIVO, self::PAUSADO];

    /** @var list<string> */
    protected $auditInclude = ['title', 'audience', 'tower_code', 'frequency', 'ends_on', 'status'];

    protected $table = 'complex_scheduled_notices';

    protected $fillable = [
        'complex_id', 'title', 'body', 'audience', 'tower_code', 'is_important', 'frequency', 'day_of_month', 'lasts_days',
        'due_at', 'next_at', 'ends_on', 'status', 'last_sent_at', 'last_note', 'created_by',
    ];

    protected $attributes = ['status' => self::ACTIVO];

    protected $casts = [
        'is_important' => 'boolean', 'day_of_month' => 'integer', 'lasts_days' => 'integer', 'due_at' => 'datetime',
        'next_at' => 'datetime', 'ends_on' => 'date', 'last_sent_at' => 'datetime',
    ];
}
