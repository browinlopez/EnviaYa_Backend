<?php

declare(strict_types=1);

use App\Http\Resources\Chat\MensajeResource;
use App\Http\Resources\Comprobante\FacturaResource;
use App\Http\Resources\Producto\CategoriaDeProductoResource;
use App\Http\Resources\Usuario\AvisoResource;
use App\Http\Resources\Usuario\DomiciliarioDelAltaResource;
use App\Models\Chat\Message;
use App\Models\Domiciliary;
use App\Models\Invoice\Invoice;
use App\Models\Notification;
use App\Models\Product\Category;

// Cinco respuestas soltaban el modelo entero: una columna nueva se publicaba sola.

/** @param  class-string  $clase */
function conUnaColumnaDeMas(string $clase, array $campos): object
{
    $m = new $clase;
    $m->setRawAttributes($campos + ['columna_recien_migrada' => 'no deberia salir'], true);

    return $m;
}

dataset('los cinco sitios', [
    'el mensaje que devuelve updateMessage' => [
        Message::class,
        MensajeResource::class,
        [
            'message_id' => 1, 'chat_id' => 2, 'user_id' => 3,
            'role_id' => 1, 'content' => '"hola"', 'created_at' => '2026-11-12 10:00:00',
        ],
        'chat_id',
    ],
    'la categoria de producto que devuelve update' => [
        Category::class,
        CategoriaDeProductoResource::class,
        [
            'category_id' => 7, 'name' => 'Lácteos', 'description' => 'Leche y queso',
            'state' => 1, 'business_category_id' => 2,
        ],
        'name',
    ],
    'el aviso de la campana' => [
        Notification::class,
        AvisoResource::class,
        [
            'notification_id' => 4, 'user_id' => 9, 'tipo' => 'pedido',
            'message' => 'Tu pedido va en camino', 'datos' => '{"orderSales_id":3}',
            'read' => 0, 'date' => '2026-11-12 10:00:00', 'state' => 1,
        ],
        'message',
    ],
    'el comprobante del panel' => [
        Invoice::class,
        FacturaResource::class,
        [
            'invoice_id' => 11, 'orderSales_id' => 3, 'busines_id' => 2,
            'invoice_number' => 'A-0011', 'total' => '28000.00', 'state' => 1,
            'void_reason' => null, 'snapshot' => '{}',
        ],
        'invoice_number',
    ],
    'el domiciliario que devuelve el alta' => [
        Domiciliary::class,
        DomiciliarioDelAltaResource::class,
        [
            'domiciliary_id' => 5, 'user_id' => 9, 'available' => 1,
            'document' => '1020304050', 'contract_city' => 'Bogotá',
            'qualification' => '4.80', 'state' => 1,
        ],
        'document',
    ],
]);

it('no saca una columna que la lista no tiene', function (
    string $modelo,
    string $resource,
    array $campos,
    string $clavePropia,
) {
    $fila = conUnaColumnaDeMas($modelo, $campos);

    $publicado = (new $resource($fila))->resolve();

    expect($publicado)->not->toHaveKey('columna_recien_migrada');

    // Control: una lista blanca que lo tirara todo también pasaría la de arriba.
    expect($publicado)->toHaveKey($clavePropia, $campos[$clavePropia]);
})->with('los cinco sitios');

it('CONTROL: el modelo crudo SI la saca, que es lo que se publicaba antes', function (
    string $modelo,
    string $resource,
    array $campos,
    string $clavePropia,
) {
    $fila = conUnaColumnaDeMas($modelo, $campos);

    // Control: el crudo sí la saca; si no, la prueba de arriba no significaría nada.
    expect($fila->toArray())->toHaveKey('columna_recien_migrada');
})->with('los cinco sitios');
