<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Promotion;
use App\Services\Negocios\ModulosDeLaTienda;
use Illuminate\Support\Collection;

/**
 * LO QUE REBAJAN LAS PROMOCIONES DE LA TIENDA SOBRE UN CARRITO
 *
 * Las promociones nacieron como un aviso escrito que el tendero cumplía en el
 * mostrador. Los tenderos pidieron que se aplicaran de verdad, así que ahora
 * cada una lleva una regla —un porcentaje o un «lleva N paga M»— y esto es lo
 * que la convierte en pesos.
 *
 * TRES REGLAS DE LA CASA, y cada una evita un desastre distinto:
 *
 *  1. NO SE ACUMULAN. Si dos promociones alcanzan al mismo producto se aplica
 *     LA MEJOR PARA EL CLIENTE y solo esa. Sumarlas es como se regala el
 *     inventario: dos promociones del 60 % sobre el mismo atún lo dejan gratis
 *     y encima con vuelto.
 *
 *  2. SE CALCULA EN EL SERVIDOR, SIEMPRE. La app no manda descuentos ni
 *     totales: los pide con `/orders/cotizar` y los recibe ya hechos. Es la
 *     misma lección que dejó la tarifa de domicilio, que vivía escrita en dos
 *     sitios y prometía $2.000 mientras se cobraban $14.000.
 *
 *  3. UNA PROMOCIÓN SIN PRODUCTOS ALCANZA A TODO EL CARRITO. «20 % en toda la
 *     tienda hoy» no es de ningún producto en particular, y obligar a elegir
 *     uno sería obligar a mentir.
 *
 * Solo entran las VIGENTES: enviadas, no retiradas y no vencidas. Una
 * promoción de ayer no puede rebajar el pedido de hoy.
 */
class DescuentoPorPromocion
{
    /**
     * @param  iterable  $lineas  Lo pedido: [{product_id, amount}, ...]
     * @param  Collection  $precios  products_id => precio del servidor
     * @return array{descuento: float, aplicadas: list<array{promotion_id:int,texto:string,regla:?string,ahorro:float}>, cerca: list<array{promotion_id:int,texto:string,faltan:int,producto:string}>, porProducto: array<int, float>}
     */
    public function paraElCarrito(int $negocioId, iterable $lineas, $precios): array
    {
        // Con las promociones apagadas por VeciPa'Ya ninguna rebaja, aunque siga enviada.
        if (ModulosDeLaTienda::apagado($negocioId, 'promociones')) {
            return ['descuento' => 0.0, 'aplicadas' => [], 'cerca' => [], 'porProducto' => []];
        }

        $promociones = Promotion::conUsos()->with('products')
            ->where('business_id', $negocioId)
            ->where('status', Promotion::ENVIADA)
            ->get()
            ->filter(fn (Promotion $p) => $p->vigente() && $p->descuenta());

        if ($promociones->isEmpty()) {
            return ['descuento' => 0.0, 'aplicadas' => [], 'cerca' => [], 'porProducto' => []];
        }

        /*
         * Se recorre PRODUCTO por PRODUCTO y no promoción por promoción.
         *
         * Es lo que permite la regla de no acumular: para cada línea del
         * carrito se mira cuál de las promociones que la alcanzan rebaja más,
         * y se queda esa. Al revés —recorriendo promociones— habría que llevar
         * la cuenta de qué producto ya se descontó, y ese es justo el sitio
         * donde se cuela un doble descuento.
         */
        $categorias = $promociones->contains(fn (Promotion $p) => $p->category_id !== null)
            ? Promotion::categoriasDelSurtido($negocioId, collect($lineas)->pluck('product_id')->map(fn ($i) => (int) $i)->all())
            : [];
        $ahorroPorPromocion = [];
        $ahorroPorProducto = [];
        $cerca = [];
        $total = 0.0;

        foreach ($lineas as $linea) {
            $productoId = (int) ($linea['product_id'] ?? 0);
            $cantidad = (int) ($linea['amount'] ?? 0);
            $precio = (float) ($precios[$productoId] ?? 0);

            /*
             * LAS LINEAS AL PESO NO ENTRAN AL MOTOR DE PROMOCIONES.
             *
             * Un «lleva 3, paga 2» sobre 1,18 kg no esta definido, y mezclar
             * reglas por unidad con reglas por peso en este recorrido es,
             * segun el comentario de arriba, justo donde se cuela un doble
             * descuento. Se excluyen y se avisa al crear la promocion.
             */
            if (($linea['pedido_por'] ?? null) !== null) {
                continue;
            }

            if ($cantidad < 1 || $precio <= 0) {
                continue;
            }

            $mejor = null;
            $mejorAhorro = 0.0;

            foreach ($promociones as $promocion) {
                if (! $promocion->alcanza($productoId, $categorias[$productoId] ?? null)) {
                    continue;
                }

                $ahorro = $promocion->descuentoSobre($cantidad, $precio);

                if ($ahorro > $mejorAhorro) {
                    $mejor = $promocion;
                    $mejorAhorro = $ahorro;
                }

                /*
                 * «Te falta una para que salga gratis».
                 *
                 * Un 3x2 con dos unidades en el carrito no rebaja nada, y sin
                 * decirlo el cliente paga las dos convencido de que la
                 * promoción no sirve. Se anota para que la app pueda avisar.
                 */
                if ($ahorro <= 0 && $cantidad < $promocion->minimoParaAplicar()) {
                    $cerca[$promocion->promotion_id] = [
                        'promotion_id' => (int) $promocion->promotion_id,
                        'texto' => (string) $promocion->description,
                        'faltan' => $promocion->minimoParaAplicar() - $cantidad,
                        'producto' => $this->nombreDe($promocion, $productoId),
                    ];
                }
            }

            if ($mejor === null || $mejorAhorro <= 0) {
                continue;
            }

            $total += $mejorAhorro;
            $ahorroPorProducto[$productoId] = round(($ahorroPorProducto[$productoId] ?? 0) + $mejorAhorro, 2);

            $id = (int) $mejor->promotion_id;
            $ahorroPorPromocion[$id] = [
                'promotion_id' => $id,
                'texto' => (string) $mejor->description,
                'regla' => $mejor->reglaEnPalabras(),
                'ahorro' => round(($ahorroPorPromocion[$id]['ahorro'] ?? 0) + $mejorAhorro, 2),
            ];
        }

        return [
            'descuento' => round($total, 2),
            'aplicadas' => array_values($ahorroPorPromocion),
            // Solo se avisa de lo que NO se aplicó ya por otra vía.
            'cerca' => array_values(array_diff_key($cerca, $ahorroPorPromocion)),
            // Para tachar cada línea en el carrito con lo mismo que suma el descuento.
            'porProducto' => $ahorroPorProducto,
        ];
    }

    private function nombreDe(Promotion $promocion, int $productoId): string
    {
        return (string) (
            $promocion->products->firstWhere('products_id', $productoId)?->name
            ?? 'ese producto'
        );
    }
}
