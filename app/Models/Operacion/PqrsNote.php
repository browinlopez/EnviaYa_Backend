<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Concerns\NombresDeAntes;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Movimiento en la bitácora de un PQRS.
 *
 * Sin `updated_at`: lo que se registró en un seguimiento no se edita. Poder
 * reescribirlo destruiría el valor de la bitácora, que es precisamente servir
 * de constancia cuando el cliente reclama que nadie lo atendió.
 */
class PqrsNote extends Model
{
    use NombresDeAntes;

    protected $table = 'support_request_notes';

    public const UPDATED_AT = null;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'pqrs_id' => ['support_request_id', 'int'],
    ];

    protected $fillable = ['pqrs_id', 'user_id', 'note', 'is_internal'];

    protected $casts = [
        'support_request_id' => 'integer',
        'user_id' => 'integer',
        'is_internal' => 'boolean',
    ];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
