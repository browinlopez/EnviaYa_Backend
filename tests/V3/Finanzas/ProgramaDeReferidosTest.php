<?php

declare(strict_types=1);

use App\Models\Referidos\Referido;
use App\Services\Ajustes;
use App\Services\BilleteraDeDomicilios;
use App\Services\ProgramaDeReferidos;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

function svcReferidos(): ProgramaDeReferidos
{
    return app(ProgramaDeReferidos::class);
}

function creditosReferido(int $userId): int
{
    return app(BilleteraDeDomicilios::class)->saldo($userId);
}

function completarPrimeraCompra(Pedidos $p): void
{
    $id = Flota::despachado($p, $p->domi);
    Flota::entregar($p, $id, $p->domi);
}

it('ata al referido, pero rechaza el autoreferido y el doble referido', function () {
    $padrino = Pedidos::armar();
    $code = svcReferidos()->codigoDe($padrino->vecino->getKey());

    svcReferidos()->registrarInvitacion($padrino->vecino->getKey(), $code);
    expect(Referido::count())->toBe(0);

    $amigo = Pedidos::armar();
    svcReferidos()->registrarInvitacion($amigo->vecino->getKey(), $code);
    svcReferidos()->registrarInvitacion($amigo->vecino->getKey(), $code);

    expect(Referido::where('referred_user_id', $amigo->vecino->getKey())->count())->toBe(1)
        ->and(Referido::where('referred_user_id', $amigo->vecino->getKey())->value('status'))->toBe(Referido::PENDIENTE);
});

it('apagado, el referido completa su compra y el padrino no gana nada', function () {
    $padrino = Pedidos::armar();
    $code = svcReferidos()->codigoDe($padrino->vecino->getKey());

    $amigo = Pedidos::armar();
    svcReferidos()->registrarInvitacion($amigo->vecino->getKey(), $code);
    completarPrimeraCompra($amigo);

    expect(creditosReferido($padrino->vecino->getKey()))->toBe(0)
        ->and(Referido::where('referred_user_id', $amigo->vecino->getKey())->value('status'))->toBe(Referido::PENDIENTE);
});

it('encendido, el primer amigo que califica le da un domicilio al padrino (meta 1)', function () {
    Ajustes::guardar(['operacion.referidos_activo' => true], null);

    $padrino = Pedidos::armar();
    $code = svcReferidos()->codigoDe($padrino->vecino->getKey());

    $amigo = Pedidos::armar();
    svcReferidos()->registrarInvitacion($amigo->vecino->getKey(), $code);
    completarPrimeraCompra($amigo);

    expect(creditosReferido($padrino->vecino->getKey()))->toBe(1)
        ->and(Referido::where('referred_user_id', $amigo->vecino->getKey())->value('status'))->toBe(Referido::CALIFICADO);
});

it('encendido, el segundo amigo no da premio y el tercero suma dos (metas 1 y 3)', function () {
    Ajustes::guardar(['operacion.referidos_activo' => true], null);

    $padrino = Pedidos::armar();
    $padrinoId = $padrino->vecino->getKey();
    $code = svcReferidos()->codigoDe($padrinoId);

    foreach ([1 => 1, 2 => 1, 3 => 3] as $esperado) {
        $amigo = Pedidos::armar();
        svcReferidos()->registrarInvitacion($amigo->vecino->getKey(), $code);
        completarPrimeraCompra($amigo);
        expect(creditosReferido($padrinoId))->toBe($esperado);
    }
});
