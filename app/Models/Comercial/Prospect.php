<?php

declare(strict_types=1);

namespace App\Models\Comercial;

use App\Models\Marketing\Promoter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Un posible cliente que el área comercial captó: en la calle, en un conjunto o por la web.
class Prospect extends Model
{
    protected $table = 'prospects';

    public const TIPOS = ['comprador', 'tienda', 'conjunto'];

    public const FUENTES = ['calle', 'conjunto', 'web', 'referido', 'otro'];

    public const ETAPAS = ['captado', 'contactado', 'interesado', 'registrado', 'activo', 'descartado'];

    // Mientras está en una de estas, el celular todavía puede convertirse en un registro.
    public const ABIERTAS = ['captado', 'contactado', 'interesado'];

    // Al cerrarse el prospecto ya no hay a quién llamar: el recordatorio se borra solo.
    public const SIN_SEGUIMIENTO = ['activo', 'descartado'];

    protected $fillable = [
        'kind', 'source', 'stage', 'name', 'phone', 'phone_raw', 'email',
        'complex_id', 'tower_unit', 'business_name', 'neighborhood', 'municipality_id',
        'latitude', 'longitude', 'notes',
        'promoter_id', 'captured_by', 'assigned_to', 'captured_at', 'data_consent_at',
        'converted_user_id', 'registered_at', 'first_purchase_at',
        'converted_business_id', 'converted_complex_id', 'landing_request_id',
        'next_contact_at', 'next_contact_note',
    ];

    protected $casts = [
        'captured_at' => 'datetime',
        'data_consent_at' => 'datetime',
        'registered_at' => 'datetime',
        'first_purchase_at' => 'datetime',
        'next_contact_at' => 'date:Y-m-d',
    ];

    /** @return HasMany<ProspectEvent, $this> */
    public function eventos(): HasMany
    {
        return $this->hasMany(ProspectEvent::class, 'prospect_id');
    }

    /** @return BelongsTo<Promoter, $this> */
    public function promoter(): BelongsTo
    {
        return $this->belongsTo(Promoter::class, 'promoter_id');
    }
}
