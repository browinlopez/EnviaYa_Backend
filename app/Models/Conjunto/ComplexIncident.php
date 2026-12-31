<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// Un llamado de convivencia a un apartamento. La multa, si la hay, va en `ComplexFine`.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $code
 * @property string $category
 * @property string $subject
 * @property string $description
 * @property Carbon $happened_at
 * @property string $status
 * @property string|null $resolution
 * @property Carbon|null $answered_at
 * @property Carbon|null $closed_at
 * @property string|null $fine_rule
 * @property Carbon|null $fine_warned_at
 * @property Carbon|null $fine_answer_until
 * @property Carbon $created_at
 */
class ComplexIncident extends Audit
{
    public const ENVIADO = 'enviado';

    public const RESPONDIDO = 'respondido';

    public const CERRADO = 'cerrado';

    public const ANULADO = 'anulado';

    public const ESTADOS = [self::ENVIADO, self::RESPONDIDO, self::CERRADO, self::ANULADO];

    public const ABIERTOS = [self::ENVIADO, self::RESPONDIDO];

    public const CATEGORIAS = ['ruido', 'mascotas', 'parqueadero', 'basuras', 'danos', 'zonas', 'otro'];

    /** @var list<string> */
    protected $auditEvents = ['created', 'updated'];

    // El relato no se copia a Auditoría: ahí solo importa quién lo movió y cuándo.
    /** @var list<string> */
    protected $auditInclude = ['status', 'complex_unit_id'];

    protected $table = 'complex_incidents';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'code', 'category', 'subject', 'description', 'happened_at',
        'status', 'resolution', 'created_by', 'answered_at', 'closed_at',
        'fine_rule', 'fine_warned_at', 'fine_answer_until',
    ];

    protected $casts = ['happened_at' => 'datetime', 'answered_at' => 'datetime', 'closed_at' => 'datetime', 'fine_warned_at' => 'datetime', 'fine_answer_until' => 'datetime'];

    /** @return HasMany<ComplexIncidentMessage, $this> */
    public function mensajes(): HasMany
    {
        return $this->hasMany(ComplexIncidentMessage::class, 'incident_id')->orderBy('id');
    }
}
