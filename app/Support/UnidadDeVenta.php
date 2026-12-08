<?php

declare(strict_types=1);

namespace App\Support;

/**
 * CÓMO SE VENDE UN PRODUCTO EN UNA TIENDA.
 *
 * Por unidad —una lata, un paquete— o al peso. Y al peso en las tres medidas
 * con las que se habla de verdad en el mostrador colombiano: el kilo, la
 * libra («dame una libra de queso» es más común que «500 gramos») y el gramo,
 * para lo que se vende en poca cantidad.
 *
 * Es del PAR tienda-producto y no del producto: la misma referencia va
 * empacada en una tienda y al peso en la de al lado. Por eso vive en
 * `products_business` y no en `products` ni en `ProductTypeSchema`, que
 * describe el catálogo compartido.
 *
 * Es una lista en PHP y no un ENUM de MySQL porque añadir una medida tiene
 * que costar una línea acá, no un ALTER sobre la tabla de precios de todas
 * las tiendas.
 */
class UnidadDeVenta
{
    public const UNIDAD = 'unidad';

    public const KILO = 'kg';

    public const LIBRA = 'libra';

    public const GRAMO = 'gramo';

    /**
     * El aceite, el vinagre o el jabón líquido sueltos: «me da $1.000 de
     * aceite». No se pesa en la gramera, se mide, pero para el pedido es lo
     * mismo que el kilo: precio por litro y una cantidad con decimales.
     */
    public const LITRO = 'litro';

    public const TODAS = [self::UNIDAD, self::KILO, self::LIBRA, self::GRAMO, self::LITRO];

    /**
     * Las que se MIDEN en vez de contarse: al peso y el litro.
     *
     * Se llama «al peso» por historia; lo que importa es que la cantidad
     * lleva decimales y el precio es por esa medida.
     */
    public const AL_PESO = [self::KILO, self::LIBRA, self::GRAMO, self::LITRO];

    /**
     * El techo de una cantidad pedida en esa unidad. Cien kilos es mucho
     * queso; cien gramos, poquísimo: el tope tiene que ir con la medida.
     */
    public static function maximo(?string $unidad): float
    {
        return $unidad === self::GRAMO ? 5000.0 : 100.0;
    }

    // En la V3 la libra vive en gramos: la marca `lb` es lo que deja a la API seguir diciendo «libra».
    public const GRAMOS_POR_LIBRA = 500;

    public const PORCION_MINIMA_DE_LA_LIBRA = 250;

    private const EN_LA_V3 = [
        self::UNIDAD => 'unit',
        self::KILO => 'kg',
        self::GRAMO => 'g',
        self::LITRO => 'l',
        self::LIBRA => 'g',
    ];

    /** @return array{sale_unit: string, display_unit: string|null} */
    public static function aLaV3(?string $unidad): array
    {
        $unidad = self::valida($unidad) ? $unidad : self::UNIDAD;

        return [
            'sale_unit' => self::EN_LA_V3[$unidad],
            'display_unit' => $unidad === self::LIBRA ? 'lb' : null,
        ];
    }

    public static function deLaV3(?string $saleUnit, ?string $displayUnit): string
    {
        if ($displayUnit === 'lb') {
            return self::LIBRA;
        }

        // `ml` no lo escribe nadie todavía; si llega, se nombra como el litro para no romper la app.
        return match ($saleUnit) {
            'kg' => self::KILO,
            'g' => self::GRAMO,
            'l', 'ml' => self::LITRO,
            default => self::UNIDAD,
        };
    }

    // Cuántas unidades de la V3 hay en una de las que ve la app: 500 g por libra, 1 en el resto.
    public static function factor(?string $displayUnit): int
    {
        return $displayUnit === 'lb' ? self::GRAMOS_POR_LIBRA : 1;
    }

    public static function esPeso(?string $unidad): bool
    {
        return in_array($unidad, self::AL_PESO, true);
    }

    public static function valida(?string $unidad): bool
    {
        return in_array($unidad, self::TODAS, true);
    }

    /**
     * Cómo se nombra una cantidad en esa unidad: «1,18 kg», «3 unidades».
     *
     * Se arma acá y no en cada pantalla para que el comprador, el tendero y
     * el comprobante digan exactamente lo mismo. Los decimales se recortan
     * cuando no aportan —«2 kg» y no «2,000 kg»— porque un número con ceros
     * de relleno se lee como una precisión que no existe.
     */
    public static function enPalabras(float $cantidad, ?string $unidad): string
    {
        $unidad = $unidad ?: self::UNIDAD;

        if ($unidad === self::UNIDAD) {
            $n = (int) round($cantidad);

            return $n.' '.($n === 1 ? 'unidad' : 'unidades');
        }

        // Los gramos no llevan decimales: medio gramo no se pesa ni se cobra.
        $decimales = $unidad === self::GRAMO ? 0 : 3;
        $texto = rtrim(rtrim(number_format($cantidad, $decimales, ',', '.'), '0'), ',');

        return $texto.' '.match ($unidad) {
            self::KILO => 'kg',
            self::LIBRA => $cantidad == 1 ? 'libra' : 'libras',
            self::GRAMO => 'g',
            self::LITRO => $cantidad == 1 ? 'litro' : 'litros',
            default => '',
        };
    }
}
