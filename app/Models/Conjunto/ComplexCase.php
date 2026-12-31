<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// Un caso del vecino para la administración de su conjunto; el equipo de VeciPa'Ya no lo recibe.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property int|null $user_id
 * @property string $code
 * @property string $type
 * @property string $subject
 * @property string $description
 * @property string $status
 * @property Carbon|null $answered_at
 * @property Carbon $created_at
 */
class ComplexCase extends Audit
{
    public const RECIBIDO = 'recibido';

    public const EN_GESTION = 'en_gestion';

    public const RESUELTO = 'resuelto';

    public const CERRADO = 'cerrado';

    public const ESTADOS = [self::RECIBIDO, self::EN_GESTION, self::RESUELTO, self::CERRADO];

    public const TIPOS = ['peticion', 'queja', 'reclamo', 'sugerencia'];

    /** @var list<string> */
    protected $auditEvents = ['updated'];

    // Lo que escribió el vecino no se copia a Auditoría: ahí solo importa quién movió el caso.
    /** @var list<string> */
    protected $auditInclude = ['status'];

    protected $table = 'complex_cases';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'user_id', 'code', 'type', 'subject', 'description', 'status', 'answered_at', 'closed_at',
    ];

    protected $casts = ['answered_at' => 'datetime', 'closed_at' => 'datetime'];

    /** @return HasMany<ComplexCaseMessage, $this> */
    public function mensajes(): HasMany
    {
        return $this->hasMany(ComplexCaseMessage::class, 'case_id')->orderBy('id');
    }
}
