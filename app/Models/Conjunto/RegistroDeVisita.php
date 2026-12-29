<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $invitation_id
 * @property string|null $name
 * @property string|null $document
 * @property string|null $phone
 * @property string|null $vehicle
 * @property string|null $plate
 * @property Carbon|null $anonymized_at
 * @property-read InvitacionDeVisita|null $invitacion
 */
class RegistroDeVisita extends Model
{
    public const VEHICULOS = ['carro', 'moto'];

    protected $table = 'complex_visit_registrations';

    protected $fillable = ['invitation_id', 'name', 'document', 'phone', 'vehicle', 'plate', 'policy_version', 'accepted_at'];

    protected $casts = ['accepted_at' => 'datetime', 'anonymized_at' => 'datetime'];

    /** @return BelongsTo<InvitacionDeVisita, $this> */
    public function invitacion(): BelongsTo
    {
        return $this->belongsTo(InvitacionDeVisita::class, 'invitation_id');
    }

    // «1.234.567» y «1234567» son la misma cédula, la escriba el visitante o el celador.
    public static function documento(?string $texto): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));
    }
}
