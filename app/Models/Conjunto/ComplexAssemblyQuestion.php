<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Una votación. Al cerrarla el resultado queda fijo.
/**
 * @property int $id
 * @property int $assembly_id
 * @property string $text
 * @property string $kind
 * @property list<string> $options
 * @property string $basis
 * @property bool $is_secret
 * @property string $threshold
 * @property string $threshold_of
 * @property string $status
 * @property Carbon|null $opened_at
 * @property Carbon|null $closed_at
 * @property string|null $void_reason
 * @property array<string, mixed>|null $result
 */
class ComplexAssemblyQuestion extends Audit
{
    public const SI_NO = 'si_no';

    public const OPCIONES = 'opciones';

    // La primera es la que tiene que ganar para que se apruebe.
    public const DE_SI_NO = ['Sí', 'No', 'En blanco'];

    public const POR_COEFICIENTE = 'coeficiente';

    public const POR_APARTAMENTO = 'apartamento';

    public const DE_LOS_PRESENTES = 'presentes';

    public const DE_TODOS = 'todos';

    public const BORRADOR = 'borrador';

    public const ABIERTA = 'abierta';

    public const CERRADA = 'cerrada';

    public const ANULADA = 'anulada';

    protected $table = 'complex_assembly_questions';

    protected $attributes = ['status' => self::BORRADOR];

    protected $fillable = [
        'assembly_id', 'text', 'kind', 'options', 'basis', 'is_secret', 'threshold', 'threshold_of', 'status',
        'opened_at', 'closed_at', 'void_reason', 'result', 'created_by',
    ];

    protected $casts = ['options' => 'array', 'is_secret' => 'boolean', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'result' => 'array'];
}
