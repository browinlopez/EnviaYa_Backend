<?php

declare(strict_types=1);

namespace Tests\V3\Ventas;

use App\Models\Business;
use App\Models\Domiciliary;
use App\Models\Product\ProductBusiness;
use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Tienda con dueño y surtido, vecino con dirección y domiciliario vinculado; se deshace al final.
final class Pedidos
{
    public User $dueno;

    public Business $negocio;

    public User $vecino;

    public UserAddress $direccion;

    public User $domi;

    public ProductBusiness $arroz;

    public ProductBusiness $queso;

    public static function armar(): self
    {
        $e = new self;
        [$e->dueno, $e->negocio] = Tiendas::conDueno();
        $e->vecino = Personas::con(1);
        $e->direccion = UserAddress::create([
            'user_id' => $e->vecino->getKey(), 'address' => 'Calle 10 # 5-20', 'street' => 'Casa azul',
            'latitude' => Tiendas::LAT + 0.005, 'longitude' => Tiendas::LNG, 'state' => 1,
        ]);
        $e->domi = Personas::con(3);
        $courier = Domiciliary::where('user_id', $e->domi->getKey())->firstOrFail();
        DB::table('couriers')->where('id', $courier->id)->update(['is_available' => true]);
        DB::table('business_couriers')->insert(['business_id' => $e->negocio->id, 'courier_id' => $courier->id, 'status' => 1]);
        $e->arroz = Surtido::oferta($e->negocio, 3500, 10);
        $e->queso = Surtido::oferta($e->negocio, 9000, 6, ['sale_unit' => 'libra']);

        return $e;
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $cabeceras
     */
    public function pedir(array $lineas, array $extra = [], array $cabeceras = []): TestResponse
    {
        Sanctum::actingAs($this->vecino);

        return test()->postJson('/v1/orders/orders', $extra + [
            'user_id' => $this->vecino->getKey(),
            'busines_id' => $this->negocio->id,
            'address_id' => $this->direccion->id,
            'methods_id' => 1,
            'products' => $lineas,
        ], $cabeceras);
    }

    /** @param array<string, mixed> $extra */
    public function mover(User $quien, int $pedido, int $estado, array $extra = []): TestResponse
    {
        Sanctum::actingAs($quien);

        return test()->putJson('/v1/orders/update', $extra + ['order_id' => $pedido, 'state' => $estado]);
    }

    public static function unidades(int $productoId, int $cantidad): array
    {
        return ['product_id' => $productoId, 'amount' => $cantidad];
    }

    /** @return object{status: string, fulfillment: ?string} */
    public static function enLaV3(int $venta): object
    {
        return (object) [
            'status' => (string) DB::table('sales')->where('id', $venta)->value('status'),
            'fulfillment' => DB::table('sale_fulfillments')->where('sale_id', $venta)->value('status'),
        ];
    }
}
