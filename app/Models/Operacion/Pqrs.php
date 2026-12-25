<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Business;
use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Petición, queja, reclamo o sugerencia; en la V3 vive en `support_requests`.
/**
 * @property int $id
 * @property string $code
 * @property string|null $resolution
 * @property Carbon|null $due_at
 * @property-read int $state
 */
class Pqrs extends Audit
{
    use NombresDeAntes;

    // Solo los cambios: quién movió el estado, el responsable o la respuesta, y cuándo.
    /** @var list<string> */
    protected $auditEvents = ['updated'];

    protected $table = 'support_requests';

    public const ABIERTO = 0;

    public const EN_GESTION = 1;

    public const RESUELTO = 2;

    public const CERRADO = 3;

    /** El vocabulario completo: lo pide `ActualizarPqrsRequest`, que antes
     * escribia `in:0,1,2,3` a mano. */
    public const ESTADOS = [self::ABIERTO, self::EN_GESTION, self::RESUELTO, self::CERRADO];

    /**
     * Plazo de respuesta en días hábiles aproximados, por prioridad.
     *
     * Se aplican como días corridos a propósito: contar hábiles exigiría un
     * calendario de festivos que la plataforma no tiene, y un plazo que se
     * calcula mal por exceso es peor que uno corto y honesto.
     */
    public const PLAZOS = ['alta' => 2, 'media' => 5, 'baja' => 10];

    // La V3 guarda tipo, canal y prioridad en inglés (CHECK); la API y el panel los siguen en español.
    public const TIPOS_V3 = [
        'peticion' => 'request', 'queja' => 'complaint', 'reclamo' => 'claim',
        'sugerencia' => 'suggestion', 'felicitacion' => 'compliment',
    ];

    public const CANALES_V3 = [
        'app' => 'app', 'whatsapp' => 'whatsapp', 'llamada' => 'phone_call', 'correo' => 'email', 'panel' => 'dashboard',
    ];

    public const PRIORIDADES_V3 = ['baja' => 'low', 'media' => 'medium', 'alta' => 'high'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'order_id' => ['sale_id', 'int'],
        'domiciliary_id' => ['courier_id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = [
        'code',
        'type',
        'channel',
        'priority',
        'user_id',
        'order_id',
        'business_id',
        'domiciliary_id',
        'contact_name',
        'contact_email',
        'contact_phone',
        'subject',
        'description',
        'state',
        'assigned_to',
        'due_at',
        'resolution',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'sale_id' => 'integer',
        'business_id' => 'integer',
        'courier_id' => 'integer',
        'status' => 'integer',
        'assigned_to' => 'integer',
        'due_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function getTypeAttribute(?string $valor): ?string
    {
        return self::enEspanol(self::TIPOS_V3, $valor);
    }

    public function setTypeAttribute(?string $valor): void
    {
        $this->attributes['type'] = self::enIngles(self::TIPOS_V3, $valor);
    }

    public function getChannelAttribute(?string $valor): ?string
    {
        return self::enEspanol(self::CANALES_V3, $valor);
    }

    public function setChannelAttribute(?string $valor): void
    {
        $this->attributes['channel'] = self::enIngles(self::CANALES_V3, $valor);
    }

    public function getPriorityAttribute(?string $valor): ?string
    {
        return self::enEspanol(self::PRIORIDADES_V3, $valor);
    }

    public function setPriorityAttribute(?string $valor): void
    {
        $this->attributes['priority'] = self::enIngles(self::PRIORIDADES_V3, $valor);
    }

    /** @param  array<string, string>  $mapa */
    public static function enIngles(array $mapa, ?string $valor): ?string
    {
        return $valor === null ? null : ($mapa[$valor] ?? $valor);
    }

    /** @param  array<string, string>  $mapa */
    private static function enEspanol(array $mapa, ?string $valor): ?string
    {
        return $valor === null ? null : (array_flip($mapa)[$valor] ?? $valor);
    }

    /** @return HasMany<PqrsNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(PqrsNote::class, 'support_request_id')->orderByDesc('id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Radicado consecutivo por año: PQRS-2026-00042.
     *
     * Lleva el año porque el consecutivo se reinicia y "el 42" sin año deja de
     * identificar nada al segundo año de operación. Se calcula sobre el máximo
     * existente y no sobre el conteo: si se anula un caso, contar daría un
     * número ya usado y el único de la columna lo rechazaría.
     */
    public static function siguienteRadicado(): string
    {
        $anio = now()->year;

        $ultimo = DB::table('support_requests')
            ->where('code', 'like', "PQRS-{$anio}-%")
            ->orderByDesc('code')
            ->value('code');

        $n = $ultimo ? ((int) substr($ultimo, -5)) + 1 : 1;

        return sprintf('PQRS-%d-%05d', $anio, $n);
    }

    /** ¿Se pasó del plazo sin resolverse? */
    public function vencido(): bool
    {
        if (! $this->due_at || in_array($this->state, [self::RESUELTO, self::CERRADO], true)) {
            return false;
        }

        return $this->due_at->isPast();
    }
}
