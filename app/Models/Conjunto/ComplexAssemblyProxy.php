<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// Un poder. Sin auditoría: lleva la cédula de una persona, que se borra al año.
/**
 * @property int $id
 * @property int $assembly_id
 * @property int $complex_unit_id
 * @property int|null $granted_by
 * @property string $proxy_name
 * @property string|null $proxy_document
 * @property int|null $proxy_user_id
 * @property string $status
 * @property string|null $decision_note
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 */
class ComplexAssemblyProxy extends Model
{
    public const POR_APROBAR = 'por_aprobar';

    public const APROBADO = 'aprobado';

    public const RECHAZADO = 'rechazado';

    public const RETIRADO = 'retirado';

    public const VIGENTES = [self::POR_APROBAR, self::APROBADO];

    protected $table = 'complex_assembly_proxies';

    protected $fillable = [
        'assembly_id', 'complex_unit_id', 'granted_by', 'proxy_name', 'proxy_document', 'proxy_user_id', 'status', 'decision_note', 'decided_by', 'decided_at',
    ];

    protected $casts = ['decided_at' => 'datetime'];
}
