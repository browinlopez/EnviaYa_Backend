<?php

declare(strict_types=1);

namespace App\Models\Comercial;

use Illuminate\Database\Eloquent\Model;

// Una línea de la bitácora del prospecto: nota, llamada, visita, cambio de etapa o conversión.
class ProspectEvent extends Model
{
    protected $table = 'prospect_events';

    public const UPDATED_AT = null;

    public const MANUALES = ['nota', 'llamada', 'visita'];

    protected $fillable = ['prospect_id', 'type', 'from_stage', 'to_stage', 'note', 'user_id'];
}
