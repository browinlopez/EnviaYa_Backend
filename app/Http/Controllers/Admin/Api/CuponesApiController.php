<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CuponRequest;
use App\Models\Marketing\Coupon;
use App\Support\PaginaOpcional;
use App\Support\RangoDeFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CuponesApiController extends Controller
{
    public function coupons(Request $request)
    {
        $q = Coupon::conUsos()->sinRetirar()
            ->leftJoin('businesses as b', 'b.id', '=', 'coupons.business_id')
            ->leftJoin('categories as c', 'c.id', '=', 'coupons.category_id')
            ->addSelect(['b.name as business_name', 'c.name as category_name'])
            ->orderByDesc('coupons.id');

        if ($buscar = trim((string) $request->query('search', ''))) {
            $q->where('coupons.code', 'like', '%'.strtoupper($buscar).'%');
        }

        // Los que se podían usar algún día del rango: sin fechas propias, el cupón vale siempre.
        RangoDeFechas::cruzar($q, RangoDeFechas::delPanel($request), 'coupons.starts_at', 'coupons.ends_at');

        [$filas, $meta] = PaginaOpcional::filas($request, $q);

        return response()->json(PaginaOpcional::lista($filas, $meta));
    }

    public function storeCoupon(CuponRequest $request)
    {
        $c = Coupon::create($request->validated());

        return response()->json(['message' => 'Cupón creado.', 'id' => $c->id, 'code' => $c->code], 201);
    }

    public function updateCoupon(Request $request, $id)
    {
        $c = Coupon::sinRetirar()->findOr($id, fn () => abort(404, 'El cupón no existe.'));

        /*
         * EN LINEA Y NO EN UN FormRequest, a proposito: la busqueda de arriba
         * contesta 404 cuando el registro no existe, y eso tiene que ir ANTES
         * que un error de validacion. Las reglas no se repiten: se piden a
         * `CuponRequest` en modo parcial.
         */
        $c->update($request->validate(
            CuponRequest::reglas(parcial: true, ignorar: $c->id)
        ));

        return response()->json(['message' => 'Cupón actualizado.']);
    }

    public function deleteCoupon($id)
    {
        $c = Coupon::sinRetirar()->findOr($id, fn () => abort(404, 'El cupón no existe.'));

        // Un cupón ya canjeado es parte del historial de descuentos aplicados:
        // borrarlo dejaría pedidos con un descuento que no se puede explicar.
        if ($c->uses_count > 0) {
            return response()->json([
                'message' => "No se puede eliminar: ya se canjeó {$c->uses_count} vez(ces). Desactívalo en su lugar.",
            ], 422);
        }

        // Usado solo en ventas que no cuentan: `sale_discounts` lo cita (FK RESTRICT), así que se retira.
        $c->borrarORetirar($c->redemptions()->exists());

        return response()->json(['message' => 'Cupón eliminado.']);
    }

    /** Canjes de un cupón, para ver quién lo usó. */
    public function couponRedemptions($id)
    {
        Coupon::sinRetirar()->findOr($id, fn () => abort(404, 'El cupón no existe.'));

        // El canje es la fila del descuento en la venta; quien lo usó, el comprador de esa venta.
        return response()->json(
            DB::table('sale_discounts as r')
                ->join('sales as s', 's.id', '=', 'r.sale_id')
                ->leftJoin('buyers as bu', 'bu.id', '=', 's.buyer_id')
                ->leftJoin('users as u', 'u.id', '=', 'bu.user_id')
                ->where('r.coupon_id', (int) $id)
                ->orderByDesc('r.id')
                ->limit(500)
                ->get([
                    'r.id', 'r.sale_id as order_id', 'r.amount as discount', 'r.created_at',
                    'u.id as user_id', 'u.name', 'u.email',
                ])
        );
    }

    /* ==================================================================
       NEGOCIOS DESTACADOS
       ================================================================== */
}
