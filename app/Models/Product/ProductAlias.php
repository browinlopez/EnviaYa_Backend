<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Cómo llama una tienda (o todas, con `business_id` nulo) a un producto sin código de barras.
/**
 * @property int $id
 * @property int $product_id
 * @property string $alias
 * @property int|null $business_id
 * @property string $source
 */
class ProductAlias extends Model
{
    use NombresDeAntes;

    protected $table = 'product_aliases';

    public $timestamps = true;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'alias_id' => ['id', 'int'],
        'products_id' => ['product_id', 'int'],
        'busines_id' => ['business_id', 'int'],
    ];

    protected $fillable = ['product_id', 'alias', 'business_id', 'source'];

    // La V3 compara los NULL como iguales en su único (NULLS NOT DISTINCT): «todas» ya es NULL.
    public const TODAS = null;

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    // Sin tildes, en mayúsculas y con los espacios colapsados: un espacio de más duplicaba productos.
    public static function normalizar(string $nombre): string
    {
        // Tabla explícita y no `iconv`: con TRANSLIT la «É» salía «'E» y partía las palabras.
        $n = strtr($nombre, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        ]);

        $n = mb_strtoupper($n, 'UTF-8');
        $n = (string) preg_replace('/[^A-Z0-9 ]+/u', ' ', $n);

        return trim((string) preg_replace('/\s+/', ' ', $n));
    }

    public static function resolver(string $nombre, ?int $businessId = null): ?int
    {
        $clave = self::normalizar($nombre);

        if ($clave === '') {
            return null;
        }

        $id = self::where('alias', $clave)
            ->where(fn ($q) => $q->whereNull('business_id')->when(
                $businessId !== null,
                fn ($w) => $w->orWhere('business_id', $businessId),
            ))
            // El de la tienda primero: un local puede llamar distinto lo que en el resto es otra cosa.
            ->orderByRaw('business_id IS NULL')
            ->value('product_id');

        return $id === null ? null : (int) $id;
    }
}
