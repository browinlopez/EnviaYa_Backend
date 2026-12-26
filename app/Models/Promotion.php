<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Support\Pesos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as Consulta;
use Illuminate\Support\Facades\DB;

// Promoción del dueño en `promotions`; los usos salen de `sale_discounts` (ADR-009).
/**
 * @property int $id
 * @property-read int $usos
 */
class Promotion extends Audit
{
    use HasFactory, NombresDeAntes;

    /** Escrita y guardada, todavía sin salir. */
    public const BORRADOR = 0;

    /** Ya salió a los clientes. */
    public const ENVIADA = 1;

    /*
     * El tendero la retiró.
     *
     * NO SE BORRA LA FILA, y esa es la parte que importa. El tope diario cuenta
     * lo que salió hoy: si borrar quitara la fila, el tope se esquivaría solo
     * con mandar, borrar, mandar, borrar… y los clientes recibirían cinco
     * notificaciones seguidas de la misma tienda. Retirar quita el aviso de la
     * campana de la gente; el gasto del día ya está gastado.
     */
    public const RETIRADA = 2;

    /* ---------------- LOS TIPOS DE REGLA ---------------- */

    /** Solo avisa. No toca ningún precio. */
    public const SIN_DESCUENTO = 'ninguno';

    /** «20% de descuento». El valor va en `percentage_discount`. */
    public const PORCENTAJE = 'porcentaje';

    /** «Lleva 3, paga 2». Los números van en `lleva` y `paga`. */
    public const NXM = 'nxm';

    public const TIPOS = [self::SIN_DESCUENTO, self::PORCENTAJE, self::NXM];

    // La V3 guarda el tipo en inglés; la API y la app lo siguen diciendo en español.
    public const TIPOS_V3 = [self::SIN_DESCUENTO => 'none', self::PORCENTAJE => 'percentage', self::NXM => 'buy_x_pay_y'];

    protected $table = 'promotions';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'promotion_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'code_promotions' => ['promotion_code', null],
        // Sin tope es nulo, no 0: `comoAntes` deja pasar el nulo y la app distingue «sin límite».
        'max_usos' => ['max_uses', 'int'],
        'state' => ['status', 'int'],
        'tipo' => ['type', null],
        'lleva' => ['buy_quantity', 'int'],
        'paga' => ['pay_quantity', 'int'],
    ];

    public $timestamps = true;

    protected $fillable = [
        'busines_id',
        'code_promotions',
        'description',
        'percentage_discount',
        'start_date',
        'end_date',
        'max_usos',
        'state',
        'sent_at',
        'recipients_count',
        'created_by',
        'tipo',
        'lleva',
        'paga',
        'category_id',
    ];

    protected $casts = [
        'business_id' => 'integer',
        'sent_at' => 'datetime',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'recipients_count' => 'integer',
        'status' => 'integer',
        'category_id' => 'integer',
    ];

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    // Con productos escogidos manda la lista; si no, la categoría; sin ninguna de las dos, todo.
    public function alcanza(int $productoId, ?int $categoriaDelProducto): bool
    {
        if ($this->products->isNotEmpty()) {
            return $this->products->contains(fn ($p) => (int) $p->products_id === $productoId);
        }

        return $this->category_id === null || $this->category_id === $categoriaDelProducto;
    }

    // La categoría del surtido manda sobre la del catálogo, igual que en la vitrina.
    /**
     * @param  list<int>|null  $productos  sin lista, todo el surtido de la tienda
     * @return array<int, int|null> producto => categoría
     */
    public static function categoriasDelSurtido(int $negocioId, ?array $productos = null): array
    {
        return DB::table('business_products as bp')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->where('bp.business_id', $negocioId)
            ->when($productos !== null, fn ($q) => $q->whereIn('bp.product_id', $productos))
            ->selectRaw('bp.product_id, COALESCE(bp.category_id, p.category_id) AS categoria')
            ->pluck('categoria', 'product_id')
            ->map(fn ($c) => $c === null ? null : (int) $c)
            ->all();
    }

    /** @return HasMany<DescuentoDeLaVenta, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(DescuentoDeLaVenta::class, 'promotion_id');
    }

    // Una consulta para toda la lista: sin esto cada promoción contaría sus usos por separado.
    /** @param  Builder<Promotion>  $q */
    public function scopeConUsos(Builder $q): void
    {
        $q->select($q->qualifyColumn('*'))
            ->selectSub(self::usosDe()->whereColumn('d.promotion_id', 'promotions.id'), 'usos');
    }

    public function getUsosAttribute(mixed $valor): int
    {
        if ($valor !== null || ! $this->exists) {
            return (int) $valor;
        }

        return (int) self::usosDe()->where('d.promotion_id', $this->getKey())->value('usos');
    }

    // Igual que `guard_sale_discount`: cancelar o fallar el cobro en línea devuelve el uso solo.
    private static function usosDe(): Consulta
    {
        return DescuentoDeLaVenta::soloLasQueCuentan(
            DB::table('sale_discounts as d')->join('sales as s', 's.id', '=', 'd.sale_id')
        )->selectRaw('count(*) as usos');
    }

    public function getTypeAttribute(?string $valor): ?string
    {
        return $valor === null ? null : (array_flip(self::TIPOS_V3)[$valor] ?? $valor);
    }

    public function setTypeAttribute(?string $valor): void
    {
        $this->attributes['type'] = self::TIPOS_V3[$valor ?? self::SIN_DESCUENTO] ?? $valor;
    }

    // La V3 guarda el porcentaje de 0 a 100; el código y la app siguen con la fracción (0.20).
    public function getPercentageDiscountAttribute(mixed $valor): ?float
    {
        return $valor === null ? null : round((float) $valor / 100, 4);
    }

    public function setPercentageDiscountAttribute(mixed $valor): void
    {
        $this->attributes['percentage_discount'] = $valor === null ? null : round((float) $valor * 100, 2);
    }

    /**
     * Los productos a los que se refiere la frase. Puede estar vacía.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'promotion_products', 'promotion_id', 'product_id');
    }

    /** Ya pasó su fecha. Sin fecha, no vence nunca. */
    public function vencida(): bool
    {
        return $this->end_date !== null && $this->end_date->isPast();
    }

    /**
     * Ya empezó.
     *
     * `start_date` está en la tabla desde el principio, pero hasta ahora NADIE
     * lo miraba: se escribía `now()` al publicar y ahí se quedaba. Al leerlo,
     * el tendero puede dejar lista el jueves la promoción del viernes sin que
     * se aplique antes de tiempo.
     *
     * Sin fecha de inicio se considera empezada, que es como se comportan
     * todas las que ya existen.
     */
    public function empezada(): bool
    {
        return $this->start_date === null || ! $this->start_date->isFuture();
    }

    /**
     * Se gastaron todos los usos. Sin tope no se agota nunca.
     *
     * `>=` y no `===`: si una carrera dejara el contador por encima del tope,
     * la promoción tiene que quedar agotada igual y no volverse infinita.
     */
    public function agotada(): bool
    {
        return $this->max_usos !== null && (int) $this->usos >= (int) $this->max_usos;
    }

    /** ¿Esta promoción rebaja precios, o solo avisa? */
    public function descuenta(): bool
    {
        return $this->tipo !== self::SIN_DESCUENTO && $this->tipo !== null;
    }

    /**
     * Enviada, empezada, no retirada, no vencida y con usos de sobra: se puede
     * aplicar hoy.
     *
     * Es el ÚNICO predicado de «se aplica» y lo usan los dos sitios que
     * deciden —el carrito (`DescuentoPorPromocion`) y la vitrina
     * (`ConsultaDeNegociosController`)—, así que las dos condiciones nuevas
     * entran en ambos sin tocar ninguno de los dos.
     */
    public function vigente(): bool
    {
        return (int) $this->state === self::ENVIADA
            && $this->empezada()
            && ! $this->vencida()
            && ! $this->agotada();
    }

    /**
     * CUÁNTO REBAJA sobre una línea del carrito.
     *
     * @param  int  $cantidad  Unidades de ese producto en el carrito.
     * @param  float  $precio  Precio unitario, el del servidor.
     */
    public function descuentoSobre(int $cantidad, float $precio): float
    {
        if (! $this->descuenta() || $cantidad < 1 || $precio <= 0) {
            return 0.0;
        }

        $unitario = Pesos::alCien($precio);

        // Sobre el precio ya al 100 y subiendo: $1.050 al 10 % se cobra $1.000, nunca más del porcentaje.
        if ($this->tipo === self::PORCENTAJE) {
            $rebajado = (int) (ceil(round($unitario * (1 - (float) $this->percentage_discount), 2) / 100) * 100);

            return (float) (max(0, $unitario - $rebajado) * $cantidad);
        }

        // `nxm`: por cada grupo completo de `lleva`, se regalan
        // `lleva - paga` unidades. Con 7 unidades y un 3x2 van dos grupos
        // completos —6— y sobra una que se paga: se regalan 2.
        $lleva = (int) $this->lleva;
        $paga = (int) $this->paga;

        if ($lleva < 2 || $paga < 1 || $paga >= $lleva) {
            // Una regla imposible no regala nada. Se comprueba también al
            // crearla, pero una fila vieja o tocada a mano no puede tumbar
            // el cálculo de un pedido.
            return 0.0;
        }

        $gratis = intdiv($cantidad, $lleva) * ($lleva - $paga);

        // Lo regalado vale el precio que cobra la línea, ya al 100 (`Pesos::linea`).
        return (float) ($gratis * $unitario);
    }

    /**
     * La regla en palabras, para la app.
     *
     * La arma el servidor y no la app por lo de siempre: la lee el tendero
     * al escribirla y el cliente al recibirla, y contada de dos maneras
     * distintas parecen dos promociones distintas.
     */
    public function reglaEnPalabras(): ?string
    {
        if (! $this->descuenta()) {
            return null;
        }

        if ($this->tipo === self::PORCENTAJE) {
            return round(((float) $this->percentage_discount) * 100).'% de descuento';
        }

        return "Lleva {$this->lleva}, paga {$this->paga}";
    }

    /**
     * CUÁNTAS UNIDADES HACEN FALTA para que la promoción se note.
     *
     * Un 3x2 con dos unidades en el carrito no rebaja nada, y el cliente
     * necesita saberlo ANTES de pagar: «te falta una para que salga gratis»
     * es la diferencia entre una promoción que funciona y una que enfada.
     */
    public function minimoParaAplicar(): int
    {
        return $this->tipo === self::NXM ? max(2, (int) $this->lleva) : 1;
    }

    /**
     * «Solo hoy», «Hasta el domingo», «Hasta el 14 de septiembre».
     *
     * Se arma acá y no en la app porque lo leen los dos lados —el tendero en su
     * lista y el cliente en su campana— y una fecha contada de dos maneras
     * distintas se lee como dos promociones distintas.
     */
    public function hastaEnPalabras(): ?string
    {
        if ($this->end_date === null) {
            return null;
        }

        $fin = $this->end_date->copy()->setTimezone('America/Bogota');
        $hoy = now('America/Bogota');

        if ($fin->isSameDay($hoy)) {
            return 'Solo hoy';
        }

        if ($fin->isSameDay($hoy->copy()->addDay())) {
            return 'Hasta mañana';
        }

        // Dentro de la semana se dice el día: «hasta el domingo» se entiende
        // sin mirar el calendario, y «hasta el 14/09» no.
        if ($fin->diffInDays($hoy) < 7) {
            return 'Hasta el '.$fin->locale('es')->dayName;
        }

        return 'Hasta el '.$fin->locale('es')->isoFormat('D [de] MMMM');
    }
}
