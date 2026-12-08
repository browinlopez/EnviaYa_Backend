<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $legal_name
 * @property string|null $tax_id
 * @property int $country_id
 * @property bool $is_active
 */
class Organization extends Audit
{
    protected $table = 'organizations';

    protected $fillable = ['legal_name', 'tax_id', 'country_id', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    /** @var int|null id de Colombia en `countries`, leído una vez por proceso */
    private static ?int $colombia = null;

    // Los negocios de hoy están en Colombia (ADR-003); el id sale del catálogo, no de un número fijo.
    public static function idDeColombia(): int
    {
        return self::$colombia ??= (int) DB::table('countries')->where('iso_code', 'COL')->value('id');
    }

    /** @return HasMany<Business, $this> */
    public function businesses(): HasMany
    {
        return $this->hasMany(Business::class, 'organization_id');
    }
}
