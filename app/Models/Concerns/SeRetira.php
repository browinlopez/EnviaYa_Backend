<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

// Lo que otras tablas citan no se borra: se retira con estado -1 y sale de las listas del panel.
trait SeRetira
{
    public const RETIRADO = -1;

    /** @param  Builder<static>  $q */
    public function scopeSinRetirar(Builder $q): void
    {
        $q->where($q->qualifyColumn('status'), '!=', self::RETIRADO);
    }

    public function borrarORetirar(bool $tieneHistorial): void
    {
        $tieneHistorial ? $this->forceFill(['status' => self::RETIRADO])->save() : $this->delete();
    }
}
