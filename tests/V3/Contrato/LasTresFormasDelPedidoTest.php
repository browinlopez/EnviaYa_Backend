<?php

declare(strict_types=1);

use App\Http\Resources\Pedido\PedidoDelCompradorResource;
use App\Http\Resources\Pedido\PedidoResource;
use App\Http\Resources\Pedido\RenglonDelPedidoResource;
use App\Models\Business;
use App\Models\Maps\Country;
use App\Models\Maps\Department;
use App\Models\Maps\Municipality;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Product\Product;
use App\Models\User\UserAddress;
use Illuminate\Database\Eloquent\Collection as Eloquentes;

// Tres formas del pedido, cada una para una pantalla publicada: sus diferencias quedan medidas.
function unPedidoConSuNegocio(): OrdersSales
{
    $b = new Business;
    $b->setRawAttributes([
        'busines_id' => 3,
        'name' => 'Tienda Ana',
        'address' => 'Calle 2',
        'latitude' => '4.6097100',
        'longitude' => '-74.0817500',
        'phone' => '3009999999',
        'city' => 'Bogotá',
        'state' => 1,
        'logo' => 'logo.png',
        'qualification' => '4.80',
    ], true);

    $o = new OrdersSales;
    $o->setRawAttributes([
        'orderSales_id' => 11,
        'buyer_id' => 4,
        'busines_id' => 3,
        'total' => '28000.00',
        'subtotal' => '26000.00',
        'delivery_fee' => '2000.00',
        'courier_fee' => '1500.00',
        'cash_tendered' => '50000.00',
        'weighing_state' => 0,
        'methods_id' => 1,
        'payment_state' => 1,
        'sale_date' => '2026-11-12 10:00:00',
        'is_scheduled' => 0,
        'pickup' => 0,
        'has_review' => 0,
        'state' => 4,
    ], true);

    // El municipio va como relación cargada, como lo precargan los controladores: de ahí sale city.
    $m = new Municipality;
    $m->setRawAttributes(['id' => 1, 'name' => 'Bogotá', 'department_id' => 1], true);
    $b->setRelation('municipality', $m);

    $o->setRelation('business', $b);
    $o->setRelation('address', null);
    $o->setRelation('domiciliary', null);
    $o->setRelation('details', new Eloquentes);
    $o->setRelation('promotions', new Eloquentes);
    $o->setRelation('payments', new Eloquentes);

    return $o;
}

it('la forma del tendero es un subconjunto estricto de la del comprador', function () {
    $pedido = unPedidoConSuNegocio();

    $tendero = array_keys((new PedidoResource($pedido))->resolve());
    $comprador = array_keys((new PedidoDelCompradorResource($pedido))->resolve());

    // Las dos salen del mismo pedido: una clave del panel que el historial no tiene hay que mirarla.
    expect(array_values(array_diff($tendero, $comprador)))->toBe([]);

    // Ocho más: sin domiciliary_fee (13-nov) y con llego_at (24-nov) para el seguimiento.
    expect(count($comprador) - count($tendero))->toBe(8);
});

it('el comprador YA NO recibe lo que gana el domiciliario, ni su correo', function () {
    $publicado = (new PedidoDelCompradorResource(unPedidoConSuNegocio()))->resolve();

    // domiciliary_fee es lo que gana el domiciliario: el comprador paga domicilio y no lo ve (13-nov).
    expect($publicado)->not->toHaveKey('domiciliary_fee');
    expect($publicado['domiciliary'] ?? [])->not->toHaveKey('email');

    // Control: con una respuesta vacía, «no recibe la ganancia» también sería verdad.
    expect($publicado)->toHaveKey('domicilio', '2000.00');
    expect($publicado)->toHaveKey('total');
});

it('el renglon publica catorce claves: las del peso y, al final, los detalles del oficio', function () {
    $p = new Product;
    $p->setRawAttributes([
        'products_id' => 7,
        'name' => 'Queso',
        'description' => 'Campesino',
        'image' => 'queso.png',
    ], true);
    $p->setRelation('category', null);

    $d = new OrdersSalesDetail;
    $d->setRawAttributes([
        'id' => 21,
        'quantity' => '0.540',
        'unit_price' => '18000.00',
        'sale_unit' => 'kg',
        'requested_by_unit' => 'valor',
        'requested_quantity' => '0.500',
        'weighed_at' => '2026-11-12 10:05:00',
        'line_total' => '9000.00',
    ], true);
    $d->setRelation('product', $p);
    $d->setRelation('oferta', null);

    expect(array_keys((new RenglonDelPedidoResource($d))->resolve()))->toBe([
        'orderDet_id', 'product_id', 'name', 'description', 'category', 'image',
        'amount', 'unit_price',
        // Las del peso, al final y en este orden en las dos pantallas porque son una sola lista.
        'sale_unit', 'pedido_por', 'qty_requested', 'qty_final', 'line_total',
        // Lo que el oficio necesita al armar; sin tipo de negocio sale vacío.
        'detalles',
    ]);
    expect((new RenglonDelPedidoResource($d))->resolve()['detalles'])->toBe([]);

    // Sin juzgar el desvío: eso es del pesaje, que tiene el tope; aquí sería regla en la frontera.
    expect((new RenglonDelPedidoResource($d))->resolve()['qty_final'])->toBe('0.540');
});

it('la clave city YA trae la ciudad, que sale del municipio', function () {
    $publicado = (new PedidoDelCompradorResource(unPedidoConSuNegocio()))->resolve();

    // business.city no es columna: sale del municipio; el escenario lo trae para no dar verde vacío.
    expect($publicado['business'])->toHaveKey('city');
    expect($publicado['business']['city'])->toBe('Bogotá');

    // Pedido de recogida: se fija dónde está la dirección, no su valor.
    expect(array_keys($publicado))->toContain('delivery_address');
});

it('CONTROL: el negocio de la prueba SI trae lo que de verdad existe', function () {
    // Control: con el bloque business vacío, lo de arriba no significaría nada.
    $publicado = (new PedidoDelCompradorResource(unPedidoConSuNegocio()))->resolve();

    expect($publicado['business']['name'])->toBe('Tienda Ana');
    expect($publicado['business']['phone'])->toBe('3009999999');
});

it('el pais de la direccion YA NO es nulo en el historial del comprador', function () {
    // El país salía nulo en todo el historial: la dirección no subía del departamento al país.
    $pais = new Country;
    $pais->setRawAttributes(['id' => 1, 'name' => 'Colombia', 'iso_code' => 'CO'], true);

    $depto = new Department;
    $depto->setRawAttributes(['id' => 1, 'name' => 'Cundinamarca', 'country_id' => 1], true);
    $depto->setRelation('country', $pais);

    $muni = new Municipality;
    $muni->setRawAttributes(['id' => 1, 'name' => 'Bogotá', 'department_id' => 1], true);
    $muni->setRelation('department', $depto);

    $dir = new UserAddress;
    $dir->setRawAttributes([
        'address_id' => 9,
        'address' => 'Calle 1 #2-3',
        'street' => 'Apto 301',
        'latitude' => '4.60',
        'longitude' => '-74.08',
    ], true);
    $dir->setRelation('municipality', $muni);
    $dir->setRelation('department', $depto);
    $dir->setRelation('alias', null);

    $pedido = unPedidoConSuNegocio();
    $pedido->setRelation('address', $dir);

    $publicado = (new PedidoDelCompradorResource($pedido))->resolve();

    expect($publicado['delivery_address']['country'])->toBe('Colombia');

    // Control: los tres niveles, no solo el arreglado; una dirección a medias también daría país.
    expect($publicado['delivery_address']['municipality'])->toBe('Bogotá');
    expect($publicado['delivery_address']['department'])->toBe('Cundinamarca');
});
