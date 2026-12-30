<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Un módulo prendido o apagado en un conjunto; queda en Auditoría quién lo cambió.
/**
 * @property int $complex_id
 * @property string $module
 * @property bool $is_enabled
 */
class ComplexModule extends Audit
{
    protected $table = 'complex_modules';

    protected $fillable = ['complex_id', 'module', 'is_enabled', 'updated_by'];

    protected $casts = ['is_enabled' => 'boolean'];
}
