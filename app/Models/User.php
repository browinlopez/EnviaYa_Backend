<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Buyer\Buyer;
use App\Models\Owner\Owner;
use App\Models\Reviews\BusinessReview;
use App\Models\Reviews\UserReview;
use App\Models\User\UserAddress;
use App\Notifications\RestablecerContrasena;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property int|null $email_verified_by
 * @property Carbon|null $email_verification_expires_at
 * @property string|null $email_verification_token_hash
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property array<int, string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property string|null $phone
 * @property string|null $address
 * @property int|null $area_id
 * @property string $qualification
 * @property int $status
 * @property Carbon|null $policy_accepted_at
 * @property string|null $policy_version
 * @property string|null $policy_ip
 * @property bool $must_change_password
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class User extends Authenticatable implements Auditable, MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable, \OwenIt\Auditing\Auditable;

    protected $table = 'users';

    // Las respuestas siguen diciendo `user_id`: es un alias de lectura de `id` (ADR-002).
    protected $appends = ['user_id', 'state', 'email_verification_token'];

    /** @var list<string>|null roles V3 ya leídos en esta petición */
    private ?array $rolesV3 = null;

    /*
     * Ahora sí lleva `created_at` / `updated_at`.
     *
     * Estaba en `false` porque la tabla no tenía las columnas, y sin ellas no
     * se podía responder desde cuándo existe cada registro — que es la mitad
     * de lo que pregunta cualquier reporte de crecimiento.
     *
     * La base también las rellena por su cuenta (`DEFAULT CURRENT_TIMESTAMP`),
     * porque el proyecto inserta tanto por Eloquent como por el constructor de
     * consultas y sólo uno de los dos caminos pasa por aquí.
     */
    public $timestamps = true;

    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'address',
        'qualification',
        'state',
        'status',
        'email_verified_at',
        'email_verified_by',
        'email_verification_expires_at',
        /*
         * La autorizacion de tratamiento de datos: cuando, que version de la
         * politica y desde que IP. Sin estas tres en `fillable`, Eloquent las
         * descarta EN SILENCIO al crear el usuario y el registro quedaria sin
         * la prueba del consentimiento — que es justo lo unico que hay que
         * poder demostrar.
         */
        'policy_accepted_at',
        'policy_version',
        'policy_ip',
        // La clave provisional del celador: la enciende quien se la entrega y
        // la apaga él al poner la suya.
        'must_change_password',
    ];

    /*
     * El secreto del segundo factor NUNCA sale en una respuesta. Con él, quien
     * lo lea puede generar los mismos códigos que el teléfono: el segundo factor
     * dejaría de serlo. Solo se muestra una vez, al darlo de alta, y desde su
     * propio endpoint.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'id',
        'status',
        'email_verification_token_hash',
        'deleted_at',
        /*
         * `area` NO ES UN SECRETO: está oculto para que la respuesta no cambie
         * sola.
         *
         * Eloquent serializa las relaciones que estén cargadas, y `area` la
         * carga el middleware de permisos sobre `$request->user()`. Hoy
         * ninguna ruta hace las dos cosas —pasar por ese middleware y devolver
         * el usuario entero—, así que comprobado: nada cambia. Pero el día que
         * alguien ponga `modulo:` sobre una ruta que devuelva el usuario, le
         * aparecería una clave `area` en el JSON sin haberla pedido, y eso es
         * justo lo que este trabajo prometió no hacer.
         *
         * Quien la necesite la pide por su nombre: `AreasApiController::mios`
         * construye su respuesta campo por campo y `$hidden` no le afecta.
         */
        'area',
        /*
         * Oculta por lo mismo que `area`: es una columna nueva y no tiene por
         * qué aparecer en cada respuesta que serialice un usuario (la reseña
         * con su comprador, por ejemplo). La publica, a propósito, solo
         * `UsuarioResource` —login y perfil—.
         */
        'must_change_password',
    ];

    protected $casts = [
        'status' => 'integer',
        'must_change_password' => 'boolean',
        /*
         * `decimal(3,2)`: MySQL la devuelve como cadena y SQLite como número.
         * Sin molde, el tipo de este campo en la respuesta dependía del motor.
         */
        'qualification' => 'decimal:2',
        'email_verified_at' => 'datetime',
        'email_verification_expires_at' => 'datetime',
        /*
         * Fecha y no cadena: es el dato que responde «cuando autorizo esta
         * persona», y compararlo o formatearlo como texto invita justo a los
         * errores que importan en algo que hay que poder demostrar.
         */
        'policy_accepted_at' => 'datetime',
        /*
         * CIFRADOS en la base, no solo ocultos en la respuesta. Ocultarlos
         * protege de una fuga por la API; cifrarlos protege de una fuga de la
         * base, que es la que de verdad importa para un secreto que sirve para
         * suplantar a alguien.
         */
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
        'two_factor_confirmed_at' => 'datetime',
    ];

    /** ¿Tiene el segundo factor activo y comprobado? */
    public function tieneSegundoFactor(): bool
    {
        return $this->two_factor_secret !== null
            && $this->two_factor_confirmed_at !== null;
    }

    /** @return Attribute<int, never> */
    protected function userId(): Attribute
    {
        return Attribute::get(fn () => (int) $this->getKey());
    }

    // `status` 1/0 en la V3; la API y el código siguen leyendo `state` como booleano.
    /** @return Attribute<bool, mixed> */
    protected function state(): Attribute
    {
        return Attribute::make(
            get: fn () => (int) ($this->attributes['status'] ?? 1) === 1,
            set: fn ($valor) => ['status' => $valor ? 1 : 0],
        );
    }

    // El token solo existe en el correo; la base guarda su huella y la respuesta no lo repite.
    /** @return Attribute<null, never> */
    protected function emailVerificationToken(): Attribute
    {
        return Attribute::get(fn () => null);
    }

    /** @return Attribute<int|null, never> */
    protected function rol(): Attribute
    {
        return Attribute::make(
            get: fn () => RolesDelUsuario::elegir($this->rolesV3()),
            set: fn () => throw new LogicException('El rol se asigna con RolesDelUsuario.'),
        );
    }

    /** @return Attribute<string, never> */
    protected function accessLevel(): Attribute
    {
        return Attribute::make(
            get: fn () => RolesDelUsuario::nivelDeAdmin($this->rolesV3()),
            set: fn () => throw new LogicException('El nivel se asigna con RolesDelUsuario.'),
        );
    }

    /** @return list<string> */
    public function rolesV3(): array
    {
        if (! $this->exists) {
            return [];
        }

        return $this->rolesV3 ??= app(RolesDelUsuario::class)->rolesDe((int) $this->getKey());
    }

    /**
     * Carga de una vez los roles de una lista de personas; cada una los guarda como si los hubiera pedido.
     *
     * @param  iterable<User|null>  $usuarios
     */
    public static function precargarRoles(iterable $usuarios): void
    {
        $faltan = collect($usuarios)->filter(fn ($u) => $u instanceof self && $u->exists && $u->rolesV3 === null);
        if ($faltan->isEmpty()) {
            return;
        }

        $roles = app(RolesDelUsuario::class)->rolesDeVarios($faltan->map(fn (self $u) => (int) $u->getKey())->values()->all());
        $faltan->each(fn (self $u) => $u->rolesV3 = $roles[(int) $u->getKey()] ?? []);
    }

    public function olvidarRoles(): void
    {
        $this->rolesV3 = null;
    }

    /**
     * El área del panel a la que pertenece, si es personal de la empresa.
     *
     * EXISTE PARA QUE SE CONSULTE UNA SOLA VEZ. Medido con la sonda de
     * consultas: `areas` salía DOS veces en `/admin/overview`, porque el
     * middleware `modulo` hacía su `Area::find($user->area_id)` y
     * `ResumenDelPanel::permisosDe()` hacía otro igual unos milisegundos
     * después, sobre la misma fila.
     *
     * Dos, no más: lo comprobé antes de escribirlo así. Los cinco sitios que
     * buscaban el área —tres middlewares de permisos, el resumen del panel y
     * «mis permisos»— nunca se apilan en una misma ruta, así que ninguna
     * petición pagaba tres. Los cinco usan ahora la relación de todos modos,
     * porque el día que `medios` o `categorias` se junten con `modulo` el
     * costo ya no aparece.
     *
     * Eloquent guarda una relación ya cargada en la instancia del modelo, y
     * `$request->user()` devuelve **la misma instancia** a todo el que
     * pregunte durante la petición: el primero que toque `$user->area` paga
     * la consulta y los demás leen lo que él dejó. No hay caché que invalidar
     * ni nada que vaciar entre peticiones, porque la instancia muere con la
     * petición.
     *
     * Con `area_id` nulo —cualquier comprador, tendero o domiciliario—
     * `BelongsTo` devuelve `null` **sin consultar**, así que esto no le cuesta
     * nada a quien no es del panel.
     */
    /**
     * El tipo de retorno esta puesto a proposito, y no por adorno: sin el,
     * Larastan no deduce la propiedad y los cinco sitios que usan `$user->area`
     * salen como «acceso a una propiedad que no existe». Las relaciones
     * vecinas de este modelo no lo llevan porque nadie las lee como
     * propiedad.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return HasOne<Domiciliary, $this> */
    public function domiciliary(): HasOne
    {
        return $this->hasOne(Domiciliary::class, 'user_id', 'id');
    }

    // El enlace para cambiar la contraseña, en español y con la marca (la de Laravel venía en inglés).
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new RestablecerContrasena($token));
    }

    /** @return HasOne<Buyer, $this> */
    public function buyer(): HasOne
    {
        return $this->hasOne(Buyer::class, 'user_id', 'id');
    }

    /** @return HasOne<Owner, $this> */
    public function owner(): HasOne
    {
        return $this->hasOne(Owner::class, 'user_id', 'id');
    }

    /** @return HasMany<UserReview, $this> */
    public function reviewsWritten(): HasMany
    {
        return $this->hasMany(UserReview::class, 'user_id', 'id');
    }

    /** @return HasMany<BusinessReview, $this> */
    public function businessReviews(): HasMany
    {
        return $this->hasMany(BusinessReview::class, 'buyer_id', 'id');
    }

    /** @return HasMany<Notification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'user_id', 'id');
    }

    /** @return HasMany<UserAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class, 'user_id', 'id');
    }

    /** @return BelongsToMany<Business, $this> */
    public function favoriteBusinesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_user_favorites', 'user_id', 'business_id');
    }

    /** @return BelongsToMany<Business, $this> */
    public function affiliatedBusinesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_customers', 'user_id', 'business_id');
    }

    // La tabla `rol` no existe en la V3: el nombre sale del `rol` calculado (ADR-002).
    public function getTypeAttribute(): ?string
    {
        return RolesDelUsuario::nombreDelRol($this->rol);
    }

    /**
     * Buscar por teléfono SIN QUE IMPORTE CÓMO ESTÁ ESCRITO.
     *
     * En la base conviven las dos formas --«3002464977» y «304 536 8709»--
     * porque las escriben personas distintas: unas lo teclean seguido, otras
     * lo copian de un contacto o de WhatsApp. Comparar la cadena entera hace
     * que una persona que existe salga como que no existe, y ESE fallo
     * siempre empuja a crear algo duplicado:
     *
     *   · dando de alta un domiciliario, «No hay nadie con ese dato. Créalo
     *     abajo», y se acaba con dos fichas de la misma persona;
     *   · afiliando un cliente, «No encontramos ningún comprador con ese
     *     número», con el cliente comprando en la tienda desde hace meses.
     *
     * Se comparan dígitos contra dígitos. Pierde el índice, y por eso vive
     * acá y no en cualquier listado: es para búsquedas de UNA persona que
     * alguien teclea a mano, no para filtrar una tabla.
     *
     * @param  Builder  $query
     */
    public function scopeConTelefono($query, ?string $telefono)
    {
        $digitos = preg_replace('/\D/', '', (string) $telefono);

        if ($digitos === '') {
            /* Sin dígitos no hay a quién buscar: que no devuelva a cualquiera. */
            return $query->whereRaw('1 = 0');
        }

        return $query->whereRaw(self::soloDigitos('phone').' = ?', [$digitos]);
    }

    /**
     * El trozo de SQL que deja un campo en puros dígitos.
     *
     * Aparte porque la misma limpieza hace falta sobre `document` en el alta
     * de domiciliarios, y dos copias de esto se desincronizan el día que
     * aparezca un separador nuevo.
     */
    public static function soloDigitos(string $campo): string
    {
        return sprintf(
            "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(%s, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')",
            $campo
        );
    }
}
