<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Domiciliary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// Un datáfono Bold que VeciPa'Ya le asigna a una tienda; lo pueden llevar varios domiciliarios.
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
