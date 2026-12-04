<?php

use App\Models\Area;
use App\Models\Operacion\CashDeposit;
use App\Models\Operacion\CashMovement;
use App\Models\Order\OrdersSales;
use App\Models\Rol;
use App\Models\User;
use App\Services\CustodiaDeEfectivo;
use App\Support\ErrorParaElCliente;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;

function consultaQueFalla(string $tabla): QueryException
{
    return new QueryException('mysql', "insert into `{$tabla}` (`secreto`) values (?)", ['dato-privado'], new Exception('SQLSTATE[23000]'));
}

function sinSql(string $cuerpo, string $tabla): void
{
    expect($cuerpo)->not->toContain($tabla)->not->toContain('insert into')
        ->not->toContain('dato-privado')->not->toContain('SQLSTATE');
}

it('si la base rechaza el pedido, el cliente recibe un 422 genérico, sin el SQL', function () {
    $e = escenarioPedido();
    Event::listen('eloquent.created: '.OrdersSales::class, fn () => throw consultaQueFalla('orderssales'));

    $r = $this->postJson('/v1/orders/orders', cuerpoPedido($e))
        ->assertStatus(422)->assertJsonPath('message', 'Error al crear la orden');

    sinSql($r->getContent(), 'orderssales');
    expect($r->json('error'))->toBeNull()
        ->and(DB::table('orderssales')->count())->toBe(0);
});

it('si la base falla al confirmar una consignación, el panel no ve el SQL', function () {
    Rol::firstOrCreate(['rol_id' => 3], ['name' => 'domiciliario', 'guard_name' => 'web']);
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    $domi = DB::table('domiciliary')->insertGetId([
        'user_id' => User::factory()->create(['rol' => 3])->user_id, 'available' => 1, 'qualification' => 0, 'state' => 1,
    ], 'domiciliary_id');
    $deposito = app(CustodiaDeEfectivo::class)->declararDeposito($domi, ['amount' => 1000]);
    $contable = User::factory()->create(['rol' => 4]);
    $contable->area_id = Area::where('code', 'sistema')->value('id');
    $contable->access_level = Area::NIVEL_GESTOR;
    $contable->save();
    Event::listen('eloquent.creating: '.CashMovement::class, fn () => throw consultaQueFalla('cash_movements'));
    Sanctum::actingAs($contable);

    $r = $this->putJson("/v1/admin/cash-deposits/{$deposito->id}", ['state' => 'confirmada'])
        ->assertStatus(422)->assertJsonPath('message', ErrorParaElCliente::GENERICO);

    sinSql($r->getContent(), 'cash_movements');
});

it('el mensaje escrito por nuestro código sí llega tal cual', function () {
    $confirmado = new CashDeposit;
    $confirmado->state = CashDeposit::CONFIRMADA;

    try {
        app(CustodiaDeEfectivo::class)->rechazarDeposito($confirmado, 1);
        $this->fail('Debía lanzar');
    } catch (RuntimeException $e) {
        expect(ErrorParaElCliente::esNuestro($e))->toBeTrue()
            ->and(ErrorParaElCliente::mensaje($e))->toContain('ya está confirmado');
    }
});

it('una consulta fallida o una excepción de vendor dan el genérico, y la consulta queda en el registro', function () {
    Exceptions::fake();

    try {
        User::findOrFail(987654);
    } catch (RuntimeException $ajena) {
    }

    expect(ErrorParaElCliente::mensaje(consultaQueFalla('users')))->toBe(ErrorParaElCliente::GENERICO)
        ->and(ErrorParaElCliente::mensaje($ajena, 'Otro texto'))->toBe('Otro texto');
    Exceptions::assertReported(QueryException::class);
});
