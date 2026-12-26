<?php

declare(strict_types=1);

namespace App\Http\Resources\Producto;

use App\Support\CategoriaDelNegocio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * EL PRODUCTO EN EL CATALOGO DE SU PROPIA TIENDA. La quinta de seis formas.
 *
 * Era el `map` de `ProductController::index()`, que sirve
 * `POST /v1/product/index`. Catorce campos: la mas rica de las seis.
 *
 * SU PRECIO NO COMPRUEBA LA AFILIACION, Y AQUI ESTA BIEN. Escribe
 * `$product->pivot->price` a secas, y ademas manda `amount` —las existencias—
 * y `qualification`. No es una fuga porque el endpoint comprueba la
 * PERTENENCIA: con la sesion de otro contesta «Ese negocio no es tuyo» con un
 * 403. Comprobado pidiendolo con la sesion de un comprador.
 *
 * Es su propio surtido: el tendero tiene que ver su precio y su existencia.
 * La regla de la afiliacion protege el precio de UNA TIENDA FRENTE A OTROS, no
 * frente a su dueño.
 *
 * `extra` y `business_type` tampoco estan en ninguna de las otras cinco: son
 * los campos del tipo de negocio —lo que una farmacia guarda y una tienda
 * no— y los resuelve `ProductTypeSchema`. Se RECIBEN resueltos porque el
 * controlador precarga todas las relaciones de todos los tipos en una
 * consulta; resolverlo aqui serian varias por producto.
 */
class ProductoDelCatalogoPropioResource extends JsonResource
{
    public function __construct(
        mixed $producto,
        private readonly mixed $tipoDeNegocio,
        private readonly mixed $extra,
    ) {
        parent::__construct($producto);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $product = $this->resource;
        $business = (object) ['type' => $this->tipoDeNegocio];
        $extraData = $this->extra;

        return [
            'product_id' => $product->products_id,
            'name' => $product->name,
            /*
             * EL CÓDIGO DE BARRAS, que es el «código del producto» para quien
             * atiende un mostrador: el impreso en la caja, el que lee el
             * escáner de la propia app.
             *
             * No viajaba. La ficha del producto del tendero enseñaba bajo
             * «Referencia» nuestro identificador --«Código del producto:
             * #4»-- y el de verdad, 7700000000040, estaba en la base sin que
             * nadie pudiera verlo. Así no hay manera de comprobar que el
             * producto de la estantería es el de la pantalla.
             *
             * Lo curioso es que la OTRA ruta del mismo catálogo
             * --`/negocio/productos`, con `ProductoDeLaTiendaResource`-- sí
             * lo manda desde siempre. Dos formas de la misma cosa y el campo
             * sólo en una.
             */
            'barcode' => $product->barcode,
            'description' => $product->description,
            // La de este negocio si la tiene; si no, la del producto.
            'category' => CategoriaDelNegocio::de($product->pivot->category_id ?? null, $product->category_id),
            'image' => $product->image,
            'state' => $product->state,
            /* La presentacion y de que tarjeta cuelga. Ver
               `AgrupadorDeVariantes`. Campos nuevos: una app vieja los
               ignora y sigue igual. */
            'variante' => $product->variante,
            'group' => $product->group ? [
                'group_id' => (int) $product->group->group_id,
                'name' => $product->group->name,
                'image' => $product->group->image,
            ] : null,
            'price' => $product->pivot->price,
            // Lo que le cuesta: este catálogo sólo lo ve su dueño (`negarNegocioAjeno`).
            'costo' => $product->pivot->costo !== null ? (float) $product->pivot->costo : null,
            'amount' => $product->pivot->amount,
            // Cómo lo vende esta tienda: por unidad, al peso o por litro, y si
            // acepta que se lo pidan por plata. Ver `UnidadDeVenta`.
            'sale_unit' => $product->pivot->sale_unit ?? 'unidad',
            'por_valor' => (bool) ($product->pivot->por_valor ?? false),
            'min_qty' => $product->pivot->min_qty !== null ? (float) $product->pivot->min_qty : null,
            // Lo que se mide tiene sus existencias en kilos o litros.
            'stock_weight' => (float) ($product->pivot->stock_weight ?? 0),
            // Sin fila de saldo no se lleva por inventario: el Mostrador no lo marca agotado.
            'lleva_inventario' => $product->pivot->getAttribute('disponible') !== null,
            // El mínimo propio para «se está acabando»; null usa el general de la tienda.
            'min_stock' => $product->pivot->getAttribute('min_stock') !== null ? (float) $product->pivot->getAttribute('min_stock') : null,
            /*
             * Lo creó esta tienda y el equipo aún no lo completa: la ficha
             * dice «Solo en tu tienda · El equipo lo está completando».
             */
            'propio' => $product->busines_id_propietario !== null
                && (int) $product->busines_id_propietario === (int) $product->pivot->busines_id
                && ! $product->en_catalogo_general,
            'en_revision' => $product->busines_id_propietario !== null && $product->revisado_at === null,
            'qualification' => $product->pivot->qualification,
            'business_type' => $business->type,
            'extra' => $extraData, // datos extra según tipo
        ];
    }
}
