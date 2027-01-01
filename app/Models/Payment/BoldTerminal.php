<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Domiciliary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// Un datáfono Bold que VeciPa'Ya asigna a una tienda: está en el Mostrador o con un domiciliario.
/**
 * @property int $id
 * @property int $business_id
 * @property string $serial
 * @property string $model
 * @property string|null $name
 * @property bool $en_mostrador
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 */
class BoldTerminal extends Audit
{
    // Quitarlo de la tienda no borra la fila: los cobros guardan con cuál datáfono se hicieron.
    use SoftDeletes;

    protected $table = 'bold_terminals';

    protected $fillable = ['business_id', 'serial', 'model', 'name'];

    protected $casts = ['en_mostrador' => 'boolean'];

    /** @return BelongsToMany<Domiciliary, $this> */
    public function domiciliarios(): BelongsToMany
    {
        return $this->belongsToMany(Domiciliary::class, 'courier_bold_terminal', 'bold_terminal_id', 'courier_id');
    }

    // Varios domiciliarios (repartos de antes) no dicen quién lo tiene: cuenta como en el Mostrador.
    /** @param Builder<self> $q */
    public function scopeEnElMostrador(Builder $q): void
    {
        $q->whereRaw('(SELECT count(*) FROM courier_bold_terminal cb WHERE cb.bold_terminal_id = '.$q->qualifyColumn('id').') <> 1');
    }

    /** @param Builder<self> $q */
    public function scopeLoLleva(Builder $q, int $domiciliario): void
    {
        $q->whereRaw('(SELECT count(*) FROM courier_bold_terminal cb WHERE cb.bold_terminal_id = '.$q->qualifyColumn('id').') = 1')
            ->whereHas('domiciliarios', fn ($d) => $d->where('couriers.id', $domiciliario));
    }

    public function nombre(): string
    {
        return $this->name ?: 'Datáfono '.substr($this->serial, -4);
    }

    /** @return array{id: int, serial: string, model: string, name: string} */
    public function forma(): array
    {
        return ['id' => (int) $this->id, 'serial' => $this->serial, 'model' => $this->model, 'name' => $this->nombre()];
    }
}
