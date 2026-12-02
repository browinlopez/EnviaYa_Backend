<?php

declare(strict_types=1);

namespace App\Models\Owner;

use App\Models\Business;
use App\Models\Business\VinculoDelDueno;
use App\Models\Concerns\NombresDeAntes;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $document_type_id
 * @property string|null $document_number
 * @property string|null $birth_date
 * @property string|null $contact_secondary
 * @property string|null $notes
 * @property int $status
 * @property string|null $profile_photo
 * @property-read int $owner_id
 * @property int $state
 * @property string|null $birthdate
 */
class Owner extends Authenticatable implements AuditableContract
{
    use Auditable, HasApiTokens, HasFactory, NombresDeAntes;

    protected $table = 'owners';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'owner_id' => ['id', 'int'],
        'state' => ['status', 'int'],
        'birthdate' => ['birth_date', null],
    ];

    protected $fillable = [
        'user_id',
        'document_type_id',
        'state',
        'profile_photo',
        'document_type',
        'document_number',
        'birthdate',
        'contact_secondary',
        'notes',
    ];

    protected $hidden = [
        'password',
    ];

    // Relación con negocios
    /** @return BelongsToMany<Business, $this, VinculoDelDueno> */
    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_owners', 'owner_id', 'business_id')
            ->using(VinculoDelDueno::class)
            ->withPivot('status')
            // Por nombre, como negociosDe(): si no, la app y /negocio/* elegían locales distintos.
            ->orderBy('businesses.name');
    }

    // Relación con tabla user
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /*
     * AQUÍ HABÍA UN `getProfilePhotoUrlAttribute()` Y NADIE LO LLAMABA.
     *
     * El gemelo del que había en `Product`: miraba el disco `public` del
     * contenedor para una foto que vive en R2, así que su condición era
     * siempre falsa, y la rama que sí hacía algo usaba `Storage::url()` sobre
     * el disco por defecto —`local`—, que no es el que estaba comprobando.
     *
     * No está en `$appends` ni se usa en ningún sitio del repositorio.
     */
}
