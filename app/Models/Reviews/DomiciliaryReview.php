<?php

declare(strict_types=1);

namespace App\Models\Reviews;

use App\Models\Audit\Audit;
use App\Models\Buyer\Buyer;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $courier_id
 * @property int|null $buyer_id
 * @property string $qualification
 * @property string|null $comment
 * @property int $status
 * @property Carbon|null $created_at
 * @property-read int $reviews_id
 * @property-read int $domiciliary_id
 * @property-read int $state
 */
class DomiciliaryReview extends Audit
{
    use NombresDeAntes;

    protected $table = 'courier_reviews';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'reviews_id' => ['id', 'int'],
        'domiciliary_id' => ['courier_id', 'int'],
        'state' => ['status', 'int'],
    ];

    // Ver nota en BusinessReview: la tabla ya tenía las columnas de fecha.
    public $timestamps = true;

    protected $fillable = [
        'domiciliary_id',
        'buyer_id',
        'qualification',
        'comment',
        'state',
        'sale_id',
    ];

    // El pedido solo evita calificarlo dos veces y la moderación es de la central: nada sale a la app.
    protected $hidden = ['sale_id', 'hidden_at', 'hidden_by', 'hidden_reason'];

    /*
     * `qualification` es `decimal(3,2)`, y PDO de MySQL devuelve DECIMAL como
     * CADENA mientras SQLite lo devuelve numerico. Sin molde, el tipo de este
     * campo en la respuesta dependia del motor: la suite veia 5 y la app
     * instalada recibia "5.00".
     *
     * Lo encontro la prueba de forma de `POST /v1/reviews/store`, que es la
     * que la app llama desde el modal de «califica tu pedido»: al congelarla
     * salieron cuatro `qualification` como `int`.
     */
    protected $casts = [
        'qualification' => 'decimal:2',
    ];

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /** @return BelongsTo<Buyer, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'buyer_id');
    }

    /**
     * Vuelve a promediar y lo guarda en `domiciliary.qualification`.
     *
     * Gemelo de BusinessReview::recalcularPromedio, con una diferencia que se
     * conserva a propósito: acá el suelo es 1.00 y no 0. Es lo que ya hacía el
     * camino de creación, y bajar a alguien a 0 por quedarse sin reseñas
     * activas lo dejaría peor que a quien nunca recibió ninguna.
     */
    public static function recalcularPromedio(int $domiciliaryId): float
    {
        $promedio = static::whereNull('hidden_at')->where('courier_id', $domiciliaryId)
            ->where('status', 1)
            ->avg('qualification');

        $promedio = max(1.00, min(round((float) $promedio, 2), 5.00));

        Domiciliary::whereKey($domiciliaryId)
            ->update(['qualification' => $promedio]);

        return $promedio;
    }
}
