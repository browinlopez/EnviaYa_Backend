<?php

declare(strict_types=1);

use App\Http\Resources\Chat\ChatDeLaListaResource;
use App\Http\Resources\Chat\ChatResource;
use App\Http\Resources\Negocio\MiNegocioResource;
use App\Http\Resources\Producto\ProductoDeLaTiendaResource;
use App\Http\Resources\Usuario\NegocioVinculadoResource;
use App\Models\Business;
use App\Models\Chat\Chat;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use Illuminate\Database\Eloquent\Collection as Eloquentes;

function unaTiendaPropia(): Business
{
    $b = new Business;
    $b->setRawAttributes([
        'busines_id' => 3,
        'name' => 'Tienda Ana',
        'phone' => '3009999999',
        'address' => 'Calle 2',
        'description' => 'Abarrotes',
        'NIT' => '900123456',
        'razonSocial_DCD' => 'Tienda Ana SAS',
        'logo' => 'logo.png',
        'max_courier_cash' => '200000.00',
        'credit_debt_cap' => '1000000.00',
        'type' => 1,
        'state' => 1,
        'accepting_orders' => 1,
        'qualification' => '4.80',
        'municipality_id' => 1,
        'latitude' => '4.6097100',
        'longitude' => '-74.0817500',
    ], true);

    return $b;
}

it('el panel del tendero NO recibe el tope de credito, como dice la regla', function () {
    $publicado = (new MiNegocioResource(unaTiendaPropia()))->resolve();

    expect($publicado)->not->toHaveKey('credit_debt_cap');

    // Control: con una lista vacía, la afirmación de arriba también pasaría.
    expect($publicado)->toHaveKey('max_courier_cash', 200000.0);
});

it('y el login tampoco lo manda ya: la regla se cumple en los dos sitios', function () {
    // El tope de crédito lo pone solo el equipo: el panel del tendero no lo recibe.
    $publicado = (new NegocioVinculadoResource(unaTiendaPropia()))->resolve();

    expect($publicado)->not->toHaveKey('credit_debt_cap');

    // Control: con una respuesta vacía, «no manda el tope» también sería verdad.
    expect($publicado)->toHaveKey('max_courier_cash');
    expect($publicado)->toHaveKey('accepting_orders');
});

it('el producto de la tienda lleva las CUATRO claves de configuracion del peso', function () {
    $p = new Product;
    $p->setRawAttributes([
        'products_id' => 7,
        'name' => 'Queso',
        'barcode' => '7700000000017',
        'brand' => 'Del campo',
        'description' => 'Campesino',
        'image' => 'queso.png',
        'state' => 1,
    ], true);
    $p->setRelation('category', null);

    $pb = new ProductBusiness;
    $pb->setRawAttributes([
        'price' => '18000.00',
        'amount' => 0,
        'sale_unit' => 'kg',
        'stock_weight' => '12.500',
        'min_qty' => '0.250',
        'step_qty' => '0.250',
        'expiration_date' => '2027-01-31',
        'qualification' => null,
    ], true);
    $pb->setRelation('product', $p);

    $publicado = (new ProductoDeLaTiendaResource($pb, otrasTiendas: 2))->resolve();

    // Cuatro de configuración; no confundir con las cinco del renglón, que son lo pedido y lo pesado.
    foreach (['sale_unit', 'stock_weight', 'min_qty', 'step_qty'] as $clave) {
        expect($publicado)->toHaveKey($clave);
    }
    expect($publicado)->not->toHaveKey('qty_final');
    expect($publicado)->not->toHaveKey('line_total');

    // Lo copiado de otra tienda nace en cero: el panel lo señala como trabajo pendiente del tendero.
    expect($publicado['sin_precio'])->toBeFalse();
    expect($publicado['compartido'])->toBe(2);
});

it('la lista de chats no se trae el historial de cada conversacion', function () {
    $chat = new Chat;
    $chat->setRawAttributes([
        'chat_id' => 5,
        'type' => 'private',
        'created_at' => '2026-11-12 10:00:00',
    ], true);
    $chat->setRelation('participants', new Eloquentes);
    $chat->setRelation('messages', new Eloquentes);

    $lista = (new ChatDeLaListaResource($chat))->resolve();
    $abierto = (new ChatResource($chat))->resolve();

    // La lista lleva solo la vista previa: traer cada historial para dibujarla es lo que se evita.
    expect($lista)->not->toHaveKey('messages');
    expect($lista)->toHaveKey('last_message');
    expect($abierto)->toHaveKey('messages');
    expect($abierto)->not->toHaveKey('last_message');
});
