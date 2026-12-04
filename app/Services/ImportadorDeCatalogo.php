<?php

declare(strict_types=1);

namespace App\Services;

use App\Imports\LectorDeArchivoDeCatalogo;
use App\Models\Product\CatalogUpload;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductAlias;
use App\Support\ErrorParaElCliente;
use App\Support\ProductTypeSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LA CARGA MASIVA, ARREGLADA.
 *
 * Lo que había antes tenía cuatro problemas y cada uno era suficiente para no
 * poder ponerlo en manos de un tendero:
 *
 *  1. `ProductsImport` usa `ToModel` SIN DEDUPLICAR NADA. Subir dos veces el
 *     mismo archivo duplicaba el catálogo entero, y no había nada que lo
 *     impidiera —ni en el código ni en la base, porque `products_business` no
 *     tenía ni un índice.
 *
 *  2. `ProductBusinessImport` pedía el `products_id` NUMÉRICO en la primera
 *     columna. Un tendero no puede saber ese número; nadie fuera del equipo
 *     puede.
 *
 *  3. Usaba `dump()` dentro del bucle, o sea escribía en la salida de la
 *     petición.
 *
 *  4. No había ruta: solo se invocaba desde un seeder. No era una función del
 *     producto, era algo que corría un desarrollador con acceso al servidor.
 *
 * LA IDENTIDAD ES EL CÓDIGO DE BARRAS. Es lo que hace que volver a subir el
 * mismo archivo actualice en vez de duplicar, y lo que permite que la plantilla
 * tenga tres columnas en vez de doce: lo demás sale del catálogo.
 *
 * SIN CÓDIGO SE ACEPTA EL NOMBRE EXACTO, porque hay tiendas cuyo sistema no lo
 * exporta y negarles la carga por eso sería empujarlas de vuelta al papel. Pero
 * solo si ese nombre identifica a UN producto: si hay dos que se llaman igual,
 * se rechaza la fila y se pide el código, que es justamente el caso que el
 * código de barras existe para resolver.
 */
class ImportadorDeCatalogo
{
    /** Cuántos errores se guardan. Más que esto no se lee, se tira el archivo. */
    private const MAX_ERRORES = 200;

    public function __construct(
        private CatalogoDeProductos $catalogo,
        private LectorDeArchivoDeCatalogo $lector,
    ) {}

    public function procesar(CatalogUpload $carga): void
    {
        $carga->update(['estado' => 'procesando']);

        try {
            $ruta = Storage::path($carga->archivo);

            $this->recorrer($carga, $this->lector->leer($ruta));
        } catch (\Throwable $e) {
            $carga->update([
                'estado' => 'fallida',
                'resumen' => ['error' => 'No se pudo leer el archivo. '.ErrorParaElCliente::mensaje($e, 'Revisa que sea una hoja de cálculo válida.')],
            ]);
        }
    }

    private function recorrer(CatalogUpload $carga, $filas): void
    {
        $creados = 0;
        $actualizados = 0;
        $errores = [];

        $categorias = Category::pluck('id', 'name')
            ->mapWithKeys(fn ($id, $name) => [$this->normalizar($name) => (int) $id])
            ->all();

        /*
         * La categoría que eligió el tendero al subir, para lo que el archivo
         * no clasifique. Los archivos de un punto de venta no traen columna de
         * categoría, y sin esto la carga entera se rechazaba fila por fila.
         */
        $porDefecto = $carga->category_id ? (int) $carga->category_id : null;

        /*
         * EL TIPO DE NEGOCIO, UNA SOLA VEZ Y FUERA DEL BUCLE.
         *
         * De aqui sale que una drogueria pueda subir presentacion,
         * contenido, registro INVIMA y si pide formula en el mismo
         * archivo que el precio.
         *
         * `aliasDeCarga` devuelve vacio para los tipos que no declaran
         * columnas, y con el array vacio no se lee nada: para una tienda
         * el camino queda exactamente como estaba.
         */
        $tipo = (int) DB::table('businesses')
            ->where('id', $carga->busines_id)
            ->value('business_category_id');

        $aliasExtra = ProductTypeSchema::aliasDeCarga($tipo);
        $modeloExtra = ProductTypeSchema::model($tipo);

        foreach ($filas as $i => $fila) {
            // +2: la fila 1 son los encabezados y las hojas se cuentan desde 1.
            $numero = $i + 2;

            $f = $this->leerFila($fila);

            if ($f === null) {
                continue; // fila vacía, no es un error
            }

            if ($f['precio'] === null) {
                $errores[] = ['fila' => $numero, 'motivo' => 'Falta el precio.'];

                continue;
            }

            try {
                // En un punto de guardado: en PostgreSQL un fallo sin él tumba el resto de la carga.
                $producto = DB::transaction(function () use ($f, $categorias, $numero, &$errores, $porDefecto, $carga) {
                    return $this->resolverProducto($f, $categorias, $numero, $errores, $porDefecto, (int) $carga->busines_id);
                });
            } catch (\Throwable $e) {
                $errores[] = ['fila' => $numero, 'motivo' => ErrorParaElCliente::mensaje($e, 'No se pudo guardar esta fila.')];

                continue;
            }

            if (! $producto) {
                continue; // el motivo ya quedó en $errores
            }

            $unidad = DB::table('business_products')
                ->where('business_id', $carga->busines_id)
                ->where('product_id', $producto->id)
                ->where('is_active', true)
                ->value('sale_unit');
            $existia = $unidad !== null;

            // La plantilla cuenta unidades: lo que se vende al peso no se pisa con su columna de cantidad.
            try {
                DB::transaction(fn () => $this->catalogo->agregarATienda(
                    (int) $carga->busines_id,
                    (int) $producto->id,
                    $f['precio'],
                    $existia && $unidad !== 'unit' ? null : $f['cantidad'],
                ));
            } catch (\Throwable $e) {
                // Un producto privado de otra tienda o una cantidad que la V3 rechaza: la fila sola cae.
                $errores[] = ['fila' => $numero, 'motivo' => 'Ese producto no se pudo poner en tu tienda.'];

                continue;
            }

            /*
             * LO DEL TIPO VA DESPUES, Y SU FALLO NO TUMBA LA FILA.
             *
             * El precio y las existencias ya entraron. Si el registro
             * INVIMA viene raro, lo que NO se puede hacer es rechazar la
             * fila entera: el producto quedaria fuera del surtido
             * --invisible para quien compra-- por un dato que no hace
             * falta para venderlo. El motivo queda en el resumen.
             *
             * `updateOrCreate` por `products_id` para que volver a subir el
             * mismo archivo siga siendo inofensivo, como el resto de la
             * carga.
             */
            if ($aliasExtra !== []) {
                $extra = $this->leerExtra($aliasExtra, $fila, $numero, $errores);

                /*
                 * LOS COMUNES VAN AL PRODUCTO, NO A LA TABLA DEL TIPO.
                 *
                 * Contenido, envase y si necesita frio describen el articulo
                 * igual en los cuatro oficios, asi que viven en `products`.
                 * Separarlos aqui es lo que permite que una TIENDA --que no
                 * tiene tabla propia-- tambien pueda cargarlos.
                 */
                $comunes = array_intersect_key(
                    $extra,
                    array_flip(ProductTypeSchema::camposComunes()),
                );

                $delTipo = array_diff_key($extra, $comunes);

                if ($comunes !== []) {
                    $producto->fill($comunes)->save();
                }

                if ($modeloExtra && $delTipo !== []) {
                    try {
                        DB::transaction(fn () => $modeloExtra::updateOrCreate(
                            ['product_id' => (int) $producto->id],
                            $delTipo,
                        ));
                    } catch (\Throwable $e) {
                        $errores[] = [
                            'fila' => $numero,
                            'motivo' => 'El producto se cargo, pero no se pudieron guardar sus datos propios.',
                        ];
                    }
                }
            }

            $existia ? $actualizados++ : $creados++;
        }

        $carga->update([
            'estado' => 'terminada',
            'filas' => count($filas),
            'creados' => $creados,
            'actualizados' => $actualizados,
            'rechazados' => count($errores),
            'resumen' => [
                'errores' => array_slice($errores, 0, self::MAX_ERRORES),
                'truncado' => count($errores) > self::MAX_ERRORES,
            ],
        ]);
    }

    /**
     * Encontrar —o crear— el producto de una fila.
     *
     * El orden importa: primero el código, que es exacto; después el nombre,
     * que es una apuesta. Y solo se crea si la fila trae con qué.
     */
    private function resolverProducto(
        array $f,
        array $categorias,
        int $numero,
        array &$errores,
        ?int $porDefecto = null,
        ?int $businessId = null
    ): ?Product {
        if ($f['barcode'] !== null) {
            $existente = Product::where('barcode', $f['barcode'])->first();

            if ($existente) {
                return $existente;
            }
        }

        /*
         * EL ALIAS: CÓMO LLAMA ESTA TIENDA AL PRODUCTO.
         *
         * Va después del código de barras y antes del nombre, porque es una
         * decisión que alguien tomó mirando los dos productos —«ACETAMINOFEN»
         * de este archivo es «ACETAMINOFEN TABLETAS 500MG XUNIDAD» del
         * catálogo— y eso pesa más que cualquier parecido de texto.
         *
         * Sin esto, cada carga del mismo archivo volvía a crear los mismos
         * doce duplicados en el catálogo compartido de todas las tiendas.
         */
        if ($f['nombre'] !== null) {
            $porAlias = ProductAlias::resolver($f['nombre'], $businessId);

            if ($porAlias) {
                $existente = Product::find($porAlias);

                if ($existente) {
                    if ($f['barcode'] !== null && ! $existente->barcode) {
                        $existente->fill(['barcode' => $f['barcode']])->save();
                    }

                    return $existente;
                }
            }
        }

        if ($f['nombre'] !== null) {
            /*
             * Queda el nombre exacto. Lo demás —tildes, mayúsculas, espacios
             * de más— lo resuelve la consulta de alias de arriba, porque cada
             * producto tiene su propio nombre normalizado guardado como alias.
             *
             * Se hace así y no con una consulta que normalice sobre la marcha
             * porque eso obliga a `REGEXP_REPLACE`, que MySQL tiene y SQLite
             * no: la prueba no podría correr lo mismo que corre en producción,
             * que es lo único que hace que una prueba signifique algo.
             */
            $porNombre = Product::where('name', $f['nombre'])->get();

            if ($porNombre->count() === 1) {
                $p = $porNombre->first();

                /*
                 * Si la fila trae código y el producto no lo tenía, se le pone.
                 * Así el catálogo se va sanando solo con cada carga en vez de
                 * quedarse a medias para siempre.
                 */
                if ($f['barcode'] !== null && ! $p->barcode) {
                    $p->fill(['barcode' => $f['barcode']])->save();
                }

                return $p;
            }

            if ($porNombre->count() > 1) {
                $errores[] = [
                    'fila' => $numero,
                    'motivo' => "Hay {$porNombre->count()} productos que se llaman «{$f['nombre']}». Pon el código de barras para saber cuál es.",
                ];

                return null;
            }
        }

        // No está: solo se crea si la fila trae nombre y categoría.
        if ($f['nombre'] === null) {
            $errores[] = [
                'fila' => $numero,
                'motivo' => 'El código no está en el catálogo y la fila no trae nombre para darlo de alta.',
            ];

            return null;
        }

        $categoriaId = $f['categoria'] !== null
            ? ($categorias[$this->normalizar($f['categoria'])] ?? null)
            : null;

        /*
         * Si la fila no dice categoría —o dice una que no existe— cae en la
         * que el tendero eligió al subir el archivo. Es mejor que rechazarla:
         * el producto queda visible y agrupado en un sitio, y se corrige
         * después. Rechazarlo lo deja fuera del catálogo y nadie vuelve.
         */
        if ($categoriaId === null) {
            $categoriaId = $porDefecto;
        }

        if ($categoriaId === null) {
            $errores[] = [
                'fila' => $numero,
                'motivo' => $f['categoria'] === null
                    ? "«{$f['nombre']}» es nuevo y el archivo no trae categoría. Elige una al subir."
                    : "La categoría «{$f['categoria']}» no existe.",
            ];

            return null;
        }

        return $this->catalogo->proponer([
            'name' => $f['nombre'],
            'barcode' => $f['barcode'],
            'brand' => $f['marca'],
            'category_id' => $categoriaId,
        ], 'excel');
    }

    /**
     * Los encabezados de la plantilla, tolerando cómo los escribe la gente.
     *
     * `maatwebsite` ya normaliza a minúsculas con guion bajo, pero «código de
     * barras» y «codigo_barras» siguen siendo llaves distintas, y quien llena
     * el archivo no tiene por qué acertar con una de ellas.
     */
    private function leerFila($fila): ?array
    {
        $v = fn (array $llaves) => $this->primerValor($fila, $llaves);

        /*
         * `barras` y `venta1` son los nombres que usa el punto de venta de las
         * tiendas, no los de nuestra plantilla. Quien exporta su inventario no
         * va a renombrar veintisiete columnas a mano.
         */
        $barcode = $v(['codigo_barras', 'codigo_de_barras', 'barras', 'ean', 'barcode']);
        $nombre = $v(['nombre', 'nombre_producto', 'producto', 'descripcion_producto']);
        $precio = $v(['precio', 'precio_venta', 'valor', 'venta1', 'venta', 'venta_1']);
        $cantidad = $v(['cantidad', 'existencias', 'existencia', 'stock', 'amount']);
        $categoria = $v(['categoria', 'category']);
        $marca = $v(['marca', 'brand']);

        /*
         * `codigo` SOLO si de verdad parece un código de barras.
         *
         * Antes estaba en la lista de arriba sin más, y eso es un problema
         * serio con los archivos de un punto de venta: ahí `codigo` es el
         * número interno del artículo —«101608»— y no el EAN. Cargarlo
         * guardaría ese número como código de barras en `products`, que es el
         * catálogo COMPARTIDO de todas las tiendas y donde la columna es
         * ÚNICA: el número interno de una tienda bloquearía para siempre ese
         * valor, y escanear el producto de verdad nunca lo encontraría.
         *
         * Un EAN tiene entre 8 y 14 dígitos. El código interno de un punto de
         * venta tiene cinco o seis. Con eso basta para distinguirlos.
         */
        if ($barcode === null) {
            $quizas = $v(['codigo', 'cod']);
            $soloDigitos = $quizas !== null ? preg_replace('/\D/', '', (string) $quizas) : '';

            if (strlen($soloDigitos) >= 8 && strlen($soloDigitos) <= 14) {
                $barcode = $soloDigitos;
            }
        }

        // Una fila sin nada no es un error, es el final del archivo.
        if ($barcode === null && $nombre === null && $precio === null) {
            return null;
        }

        $barcode = $barcode !== null ? preg_replace('/\D/', '', (string) $barcode) : null;

        if ($barcode !== null && (strlen($barcode) < 8 || strlen($barcode) > 14)) {
            $barcode = null;
        }

        /*
         * EXISTENCIAS NEGATIVAS SON UN INVENTARIO SIN CUADRAR, NO UN DATO.
         *
         * El archivo de Mercadito Búho trae 975 negativas de 1.010 filas, una
         * de ellas de -17.144: es lo que pasa cuando un punto de venta lleva
         * años descontando ventas sin que nadie haya hecho un conteo inicial.
         * Guardarlas tal cual pondría la tienda entera en rojo el primer día.
         *
         * `null` significa «no sé», y más abajo eso se traduce en NO TOCAR las
         * existencias que ya tenga la tienda, en vez de pisarlas con un número
         * inventado. Un cero también sería inventado.
         */
        $cantidadLeida = $this->aNumero($cantidad);

        return [
            'barcode' => ($barcode === null || $barcode === '') ? null : $barcode,
            'nombre' => $nombre !== null ? trim((string) $nombre) : null,
            'marca' => $marca !== null ? trim((string) $marca) : null,
            'categoria' => $categoria !== null ? trim((string) $categoria) : null,
            'precio' => $this->aNumero($precio),
            'cantidad' => ($cantidadLeida === null || $cantidadLeida < 0) ? null : (int) $cantidadLeida,
        ];
    }

    /**
     * Los campos propios del tipo de negocio que trae esta fila.
     *
     * Devuelve SOLO lo que viene escrito: una celda vacia no entra, para que
     * volver a subir un archivo al que le falta la columna del INVIMA no
     * borre el que ya estaba guardado.
     *
     * @param  array<string, list<string>>  $alias
     * @param  array<int, array<string, mixed>>  $errores
     */
    private function leerExtra(array $alias, $fila, int $numero, array &$errores): array
    {
        $extra = [];

        foreach ($alias as $campo => $llaves) {
            $valor = $this->primerValor($fila, $llaves);

            if ($valor === null) {
                continue;
            }

            if ($campo === 'requiere_formula' || $campo === 'requiere_frio') {
                $si = $this->comoSiONo($valor);

                if ($si === null) {
                    $errores[] = [
                        'fila' => $numero,
                        'motivo' => "En «{$campo}» escribe Sí o No.",
                    ];

                    continue;
                }

                $extra[$campo] = $si;

                continue;
            }

            $extra[$campo] = trim((string) $valor);
        }

        return $extra;
    }

    /**
     * Si una celda quiere decir si o no.
     *
     * Tolerante a proposito: en los archivos de verdad esta columna llega
     * como «Si», «si», «S», «X», «1» o «TRUE» segun quien lo exporte.
     *
     * Lo que NO se hace es adivinar: cualquier otra cosa devuelve `null` y la
     * fila se queja. «Consultar» o «depende» entendido como «no» marcaria
     * como libre un medicamento que pide formula, y de los dos errores
     * posibles ese es el que importa.
     */
    private function comoSiONo($valor): ?bool
    {
        $t = mb_strtolower(trim((string) $valor));
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        if (in_array($t, ['si', 's', '1', 'true', 'x', 'verdadero', 'yes'], true)) {
            return true;
        }

        if (in_array($t, ['no', 'n', '0', 'false', 'falso', ''], true)) {
            return false;
        }

        return null;
    }

    private function primerValor($fila, array $llaves)
    {
        foreach ($llaves as $k) {
            $valor = is_array($fila) ? ($fila[$k] ?? null) : ($fila[$k] ?? null);

            if ($valor !== null && $valor !== '') {
                return $valor;
            }
        }

        return null;
    }

    /** «$ 12.500» y «12500,00» son el mismo número escrito por dos personas. */
    private function aNumero($valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (is_numeric($valor)) {
            return (float) $valor;
        }

        $limpio = preg_replace('/[^\d,.-]/', '', (string) $valor);

        // En Colombia el punto separa miles y la coma decimales.
        $limpio = str_replace('.', '', $limpio);
        $limpio = str_replace(',', '.', $limpio);

        return is_numeric($limpio) ? (float) $limpio : null;
    }

    private function normalizar(?string $t): string
    {
        return trim(mb_strtolower((string) $t));
    }
}
