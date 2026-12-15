<?php

declare(strict_types=1);

use App\Http\Resources\Chat\ChatResource;
use App\Http\Resources\Domiciliario\ContratoResource;
use App\Http\Resources\Operacion\DepositoResource;
use App\Http\Resources\Pedido\PosicionDelDomiciliarioResource;
use App\Http\Resources\Promocion\PromocionDeLaFichaResource;
use App\Http\Resources\Promocion\PromocionResource;
use App\Models\Chat\Chat;
use App\Models\Operacion\CashDeposit;
use App\Models\Order\OrderGeolocation;
use App\Models\Promotion;
use Illuminate\Database\Eloquent\Collection as Eloquentes;

// Cada Resource contra el literal del controlador: una clave renombrada no falla al compilar.

it('la promocion de la ficha da la misma forma que las dos copias que habia', function () {
    $p = new Promotion;
    $p->setRawAttributes([
        'promotion_id' => '12',
        'busines_id' => 3,
        'description' => 'Compra 2 y el tercero va gratis',
        'tipo' => Promotion::NXM,
        'lleva' => 3,
        'paga' => 2,
        'end_date' => now()->addDays(2)->toDateTimeString(),
        'start_date' => now()->subDay()->toDateTimeString(),
        'state' => 1,
        'usos' => 0,
        'recipients_count' => 0,
    ], true);

    // El literal de ConsultaDeNegociosController; las dos copias eran idénticas.
    $comoEstaba = [
        'promotion_id' => (int) $p->promotion_id,
        'texto' => (string) $p->description,
        'regla' => $p->reglaEnPalabras(),
        'hasta_texto' => $p->hastaEnPalabras(),
        'tipo' => $p->descuenta() ? (string) $p->tipo : Promotion::SIN_DESCUENTO,
        'porcentaje' => null,
    ];

    // toEqual por las fechas (toBe compara identidad); el orden de las claves va aparte.
    expect((new PromocionDeLaFichaResource($p))->resolve())->toEqual($comoEstaba);
    expect(array_keys((new PromocionDeLaFichaResource($p))->resolve()))
        ->toBe(array_keys($comoEstaba));

    // El driver da '12' como cadena y la app espera un entero.
    expect((new PromocionDeLaFichaResource($p))->resolve()['promotion_id'])->toBeInt();
});

it('la del comprador NO es la del panel, que es el motivo de que haya dos', function () {
    $p = new Promotion;
    $p->setRawAttributes([
        'promotion_id' => 12, 'busines_id' => 3, 'description' => 'x',
        'tipo' => Promotion::SIN_DESCUENTO, 'state' => 1, 'usos' => 4,
        'max_usos' => 50, 'recipients_count' => 80,
    ], true);

    $comprador = array_keys((new PromocionDeLaFichaResource($p))->resolve());
    $panel = array_keys((new PromocionResource($p))->resolve());

    // Con la del panel, el comprador vería usos y destinatarios de la tienda.
    expect($comprador)->toHaveCount(6);
    expect(count($panel))->toBeGreaterThan(count($comprador));

    foreach (['usos', 'max_usos', 'destinatarios', 'busines_id'] as $delPanel) {
        expect($comprador)->not->toContain($delPanel);
    }
});

it('la ultima posicion da la misma forma que el array que habia', function () {
    $g = new OrderGeolocation;
    $g->setRawAttributes([
        'order_geolocation_id' => 1,
        'domiciliary_id' => 7,
        'orderSales_id' => 3,
        'latitude' => '4.6097100',
        'longitude' => '-74.0817500',
        'state' => 1,
        'created_at' => '2026-11-12 10:00:00',
    ], true);

    $comoEstaba = [
        'latitude' => $g->latitude,
        'longitude' => $g->longitude,
        'orderSales_id' => $g->orderSales_id,
        'state' => $g->state,
        'created_at' => $g->created_at,
    ];

    expect((new PosicionDelDomiciliarioResource($g))->resolve())->toEqual($comoEstaba);
    expect(array_keys((new PosicionDelDomiciliarioResource($g))->resolve()))
        ->toBe(array_keys($comoEstaba));
});

it('el chat da la misma forma que formatChatResponse', function () {
    $chat = new Chat;
    $chat->setRawAttributes([
        'chat_id' => 5,
        'type' => 'private',
        'created_at' => '2026-11-12 10:00:00',
    ], true);

    // Sin filas: se comprueba la envoltura; los hijos tienen su propia prueba.
    $chat->setRelation('participants', new Eloquentes);
    $chat->setRelation('messages', new Eloquentes);

    $publicado = (new ChatResource($chat))->resolve();

    expect(array_keys($publicado))
        ->toBe(['chat_id', 'type', 'created_at', 'participants', 'messages']);

    // Resuelto: el Resource crudo mete la envoltura data y cambiaría la respuesta.
    expect($publicado['participants'])->toBeArray();
    expect($publicado['messages'])->toBeArray();
});

it('el acuerdo da la misma forma, y acepta la fila cruda que le llega', function () {
    // suyo() da la fila cruda de un join, no un modelo: tiparlo como modelo daba 500.
    $d = (object) [
        'domiciliary_id' => 5,
        'user_id' => 9,
        'document' => '1020304050',
        'contract_signed_at' => null,
        'contract_city' => 'Bogotá',
        'contract_media_id' => null,
        'name' => 'Ana',
    ];

    $texto = [['tipo' => 'titulo', 'texto' => 'Acuerdo de colaboración']];

    expect((new ContratoResource($d, null, $texto))->resolve())->toBe([
        'firmado' => false,
        'firmado_el' => null,
        'ciudad' => 'Bogotá',
        'documento' => '1020304050',
        'nombre' => 'Ana',
        'falta_documento' => false,
        'url' => null,
        'texto' => $texto,
    ]);

    // Sin cédula, la pantalla la pide antes de firmar en vez de fallar al final.
    $sinCedula = clone $d;
    $sinCedula->document = null;

    expect((new ContratoResource($sinCedula, null, $texto))->resolve()['falta_documento'])
        ->toBeTrue();
});

it('la consignacion no publica una columna que la lista no tiene', function () {
    $dep = new CashDeposit;
    $dep->setRawAttributes([
        'id' => 3, 'courier_id' => 7, 'channel' => CashDeposit::CONSIGNACION,
        'amount' => '150000.00', 'status' => CashDeposit::PENDIENTE, 'reference' => 'ABC-1',
        'columna_recien_migrada' => 'no deberia salir',
    ], true);

    $publicado = (new DepositoResource($dep))->resolve();

    expect($publicado)->not->toHaveKey('columna_recien_migrada');
    expect($publicado)->toHaveKey('amount', '150000.00');

    // Control: el crudo sí la saca; un Resource vacío pasaría la de arriba.
    expect($dep->toArray())->toHaveKey('columna_recien_migrada');
});

it('la promoción de la ficha dice su porcentaje entero para pintar el precio rebajado', function () {
    $p = new Promotion;
    $p->setRawAttributes([
        'promotion_id' => 7, 'busines_id' => 3, 'description' => 'Arroz al 20 %',
        'type' => 'percentage', 'percentage_discount' => 20, 'state' => 1, 'usos' => 0, 'recipients_count' => 0,
    ], true);

    $ficha = (new PromocionDeLaFichaResource($p))->resolve();

    expect($ficha['tipo'])->toBe(Promotion::PORCENTAJE)->and($ficha['porcentaje'])->toBe(20)
        ->and($ficha['regla'])->toBe('20% de descuento');
});
