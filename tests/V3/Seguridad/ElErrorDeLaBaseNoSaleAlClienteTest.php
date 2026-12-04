<?php

declare(strict_types=1);

use App\Models\Operacion\CashDeposit;
use App\Models\Order\OrdersSales;
use App\Services\CustodiaDeEfectivo;
use App\Support\ErrorParaElCliente;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('si la base rechaza el pedido, el cliente recibe un 422 genérico, sin el SQL', function () {
    $e = Pedidos::armar();
    Event::listen('eloquent.created: '.OrdersSales::class, function () {
        throw new QueryException('pgsql_v3', 'update "sales" set "discount" = 10500', [], new Exception('ck_sales_amounts'));
    });

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('message', 'Error al crear la orden');

    expect($r->getContent())->not->toContain('sales')->not->toContain('ck_sales_amounts')
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('si la base falla al confirmar una consignación, el panel recibe el genérico, sin el SQL', function () {
    $e = Pedidos::armar();
    Flota::como($e->domi);
    $deposito = $this->postJson('/v1/domiciliaries/deposits', ['amount' => 1000])->assertCreated()->json('deposit.id');
    $this->mock(CustodiaDeEfectivo::class)->shouldReceive('confirmarDeposito')
        ->andThrow(new QueryException('pgsql_v3', 'insert into "cash_movements" ("secreto") values (?)', ['dato-privado'], new Exception('SQLSTATE[23514]')));

    Flota::como(Personas::con(4));
    $r = $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada'])
        ->assertStatus(422)->assertJsonPath('message', ErrorParaElCliente::GENERICO);

    expect($r->getContent())->not->toContain('cash_movements')->not->toContain('dato-privado')->not->toContain('SQLSTATE');
});

it('el mensaje escrito por nuestro código sí llega tal cual', function () {
    $confirmado = new CashDeposit;
    $confirmado->status = CashDeposit::CONFIRMADA;

    try {
        app(CustodiaDeEfectivo::class)->rechazarDeposito($confirmado, 1);
        $this->fail('Debía lanzar');
    } catch (RuntimeException $e) {
        expect(ErrorParaElCliente::mensaje($e))->toContain('ya está confirmado');
    }
});

it('una consulta fallida o una excepción de vendor dan el genérico, y la consulta queda en el registro', function () {
    Exceptions::fake();

    try {
        OrdersSales::findOrFail(987654321);
    } catch (RuntimeException $ajena) {
    }

    $consulta = new QueryException('pgsql_v3', 'select 1', [], new Exception('x'));
    expect(ErrorParaElCliente::mensaje($consulta))->toBe(ErrorParaElCliente::GENERICO)
        ->and(ErrorParaElCliente::mensaje($ajena, 'Otro texto'))->toBe('Otro texto');
    Exceptions::assertReported(QueryException::class);
});
