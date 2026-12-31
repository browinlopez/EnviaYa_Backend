<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Una multa que decidió el consejo o la asamblea. Solo se cobra cuando queda en firme.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $incident_id
 * @property int|null $charge_id
 * @property string $status
 * @property string $amount
 * @property string $first_amount
 * @property string $reason
 * @property string $decided_by
 * @property Carbon $decided_on
 * @property string $minutes
 * @property Carbon $appeal_until
 * @property Carbon|null $appealed_at
 * @property string|null $appeal_answer
 * @property string|null $appeal_minutes
 * @property Carbon|null $finished_at
 * @property string|null $void_reason
 */
class ComplexFine extends Audit
{
    public const IMPUESTA = 'impuesta';

    public const APELADA = 'apelada';

    public const EN_FIRME = 'en_firme';

    public const REVOCADA = 'revocada';

    public const ANULADA = 'anulada';

    public const EN_PROCESO = [self::IMPUESTA, self::APELADA];

    public const DECIDEN = ['consejo', 'asamblea'];

    // El relato no se copia a Auditoría.
    /** @var list<string> */
    protected $auditInclude = ['status', 'amount', 'decided_by', 'decided_on', 'minutes', 'charge_id'];

    protected $table = 'complex_fines';

    protected $fillable = [
        'complex_id', 'incident_id', 'charge_id', 'status', 'amount', 'first_amount', 'reason', 'decided_by', 'decided_on', 'minutes',
        'appeal_until', 'appealed_at', 'appeal_answer', 'appeal_minutes', 'finished_at', 'void_reason', 'created_by',
    ];

    protected $casts = ['decided_on' => 'date', 'appeal_until' => 'datetime', 'appealed_at' => 'datetime', 'finished_at' => 'datetime'];

    public function seApela(): bool
    {
        return $this->status === self::IMPUESTA && $this->appeal_until->isFuture();
    }

    /** @return array<string, mixed> */
    public function ficha(): array
    {
        return [
            'id' => $this->id, 'status' => $this->status, 'amount' => (float) $this->amount, 'first_amount' => (float) $this->first_amount,
            'reason' => $this->reason, 'decided_by' => $this->decided_by, 'decided_on' => $this->decided_on->toDateString(), 'minutes' => $this->minutes,
            'appeal_until' => $this->appeal_until->toIso8601String(), 'can_appeal' => $this->seApela(), 'appealed_at' => $this->appealed_at?->toIso8601String(),
            'appeal_answer' => $this->appeal_answer, 'appeal_minutes' => $this->appeal_minutes,
            'finished_at' => $this->finished_at?->toIso8601String(), 'void_reason' => $this->void_reason, 'charged' => $this->charge_id !== null,
        ];
    }
}
