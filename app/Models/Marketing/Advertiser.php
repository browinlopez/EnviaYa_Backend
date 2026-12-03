<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Models\Business;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Concerns\SeRetira;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Anunciante: marca externa o negocio de la plataforma.
 */
class Advertiser extends Model
{
    use NombresDeAntes, SeRetira;

    protected $table = 'advertisers';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['state' => ['status', 'int']];

    protected $fillable = [
        'name',
        'business_id',
        'contact_name',
        'contact_email',
        'contact_phone',
        'tax_id',
        'notes',
        'state',
    ];

    protected $casts = [
        'business_id' => 'integer',
        'status' => 'integer',
    ];

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return HasMany<AdCampaign, $this> */
    public function campaigns(): HasMany
    {
        return $this->hasMany(AdCampaign::class, 'advertiser_id');
    }
}
