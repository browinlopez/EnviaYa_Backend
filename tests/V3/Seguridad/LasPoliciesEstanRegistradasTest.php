<?php

declare(strict_types=1);

use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\Product\Product;
use App\Models\User;
use App\Policies\DomiciliaryPolicy;
use App\Policies\OrdersSalesPolicy;
use Illuminate\Support\Facades\Gate;

// Una Policy que no se encuentra no lanza: simplemente no se aplica, y nadie se entera.

it('las dos policies resuelven para su modelo', function () {
    expect(Gate::getPolicyFor(Domiciliary::class))->toBeInstanceOf(DomiciliaryPolicy::class);
    expect(Gate::getPolicyFor(OrdersSales::class))->toBeInstanceOf(OrdersSalesPolicy::class);

    // Control: sin esto, un resolvedor que inventara policies también pasaría.
    expect(Gate::getPolicyFor(Product::class))->toBeNull();
});

it('las dos puertas con nombre estan definidas', function () {
    // Una puerta borrada falla cerrada, pero deja la pantalla muerta sin decir por qué.
    expect(Gate::has('ver-ubicacion-del-domiciliario'))->toBeTrue();
    expect(Gate::has('ver-y-editar-domiciliario'))->toBeTrue();

    expect(Gate::has('puerta-que-nadie-definio'))->toBeFalse();
});

it('los tres motivos del rechazo al mover un pedido se conservan', function () {
    // Son contrato con la app, que los pinta tal cual; quién puede lo cubren las pruebas por HTTP.
    $politica = new OrdersSalesPolicy;

    $pedido = new OrdersSales;
    $pedido->setRawAttributes([
        'id' => 11,
        'business_id' => 3,
        'fulfillment_type' => 'delivery',
        'status' => 'pending',
    ], true);
    $pedido->setRelation('domiciliary', null);

    $nadie = new User;
    $nadie->setRawAttributes(['id' => 999], true);

    foreach ([
        2 => 'Solo el negocio del pedido puede aceptarlo.',
        3 => 'Solo el negocio o el domiciliario que lo toma pueden despacharlo.',
        4 => 'Solo el domiciliario asignado puede marcar la entrega.',
        9 => 'Transición no reconocida.',
    ] as $destino => $esperado) {
        $veredicto = $politica->moverA($nadie, $pedido, $destino, null);

        expect($veredicto->denied())->toBeTrue();
        expect($veredicto->message())->toBe($esperado);
    }
});

it('CONTROL: la policy tambien sabe decir SI', function () {
    // Una Policy que negara siempre pasaría lo de arriba con los mensajes correctos.
    $politica = new OrdersSalesPolicy;

    $repartidor = new User;
    $repartidor->setRawAttributes(['id' => 77], true);

    $domiciliario = new Domiciliary;
    $domiciliario->setRawAttributes(['id' => 5, 'user_id' => 77], true);

    $pedido = new OrdersSales;
    $pedido->setRawAttributes([
        'id' => 11,
        'business_id' => 3,
        'fulfillment_type' => 'delivery',
        'status' => 'in_transit',
    ], true);
    $pedido->setRelation('domiciliary', $domiciliario);

    expect($politica->moverA($repartidor, $pedido, 4, null)->allowed())->toBeTrue();
});
