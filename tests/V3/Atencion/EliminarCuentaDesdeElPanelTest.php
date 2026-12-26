<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Operacion\LandingRequest;
use App\Models\User;
use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function pedidoDeEliminar(?string $correo, string $codigo = 'SOL-2099-00101'): LandingRequest
{
    $s = new LandingRequest;
    $s->forceFill([
        'code' => $codigo, 'type' => 'eliminacion', 'state' => LandingRequest::NUEVA,
        'contact' => $correo ?? '3001234567', 'contact_email' => $correo, 'due_at' => now()->addWeekdays(15),
    ])->save();

    return $s;
}

it('elimina la cuenta que pidió la web, cierra la solicitud con la nota y deja rastro', function () {
    $vecino = Personas::con(1);
    $vecino->createToken('app');
    $s = pedidoDeEliminar(strtoupper($vecino->email));
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));
    $rastro = Mockery::spy();
    Log::partialMock()->shouldReceive('channel')->with('audit')->andReturn($rastro);

    $this->postJson("/v1/admin/solicitudes/{$s->id}/eliminar-cuenta", ['resolution' => 'Verificada por correo.'])
        ->assertOk()->assertJsonPath('user_id', $vecino->getKey());

    $fila = DB::table('users')->where('id', $vecino->getKey())->first();
    expect($fila->name)->toBe(BajaDeLaCuenta::NOMBRE)
        ->and($fila->email)->toBe("eliminada-{$vecino->getKey()}@vecipaya.invalid")
        ->and($fila->deleted_at)->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->where('tokenable_id', $vecino->getKey())->exists())->toBeFalse();

    $s->refresh();
    expect($s->state)->toBe(LandingRequest::ATENDIDA)
        ->and($s->handled_at)->not->toBeNull()
        ->and($s->resolution)->toBe('Cuenta eliminada. Verificada por correo.');
    $rastro->shouldHaveReceived('info')
        ->with('cuenta-eliminada', Mockery::on(fn ($c) => $c['cuenta'] === $vecino->getKey() && $c['solicitud'] === $s->code));
});

it('pide permiso de gestionar solicitudes', function () {
    $vecino = Personas::con(1);
    $s = pedidoDeEliminar($vecino->email);

    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_CONSULTA]));
    $this->postJson("/v1/admin/solicitudes/{$s->id}/eliminar-cuenta")->assertForbidden();

    Sanctum::actingAs(Personas::con(1));
    $this->postJson("/v1/admin/solicitudes/{$s->id}/eliminar-cuenta")->assertForbidden();

    expect(DB::table('users')->where('id', $vecino->getKey())->value('deleted_at'))->toBeNull()
        ->and($s->fresh()->state)->toBe(LandingRequest::NUEVA);
});

it('si la cuenta no existe o ya se borró lo dice y no cierra la solicitud', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $sinCuenta = pedidoDeEliminar('nadie-'.uniqid().'@ejemplo.co');
    $this->postJson("/v1/admin/solicitudes/{$sinCuenta->id}/eliminar-cuenta")
        ->assertStatus(422)->assertJsonPath('message', 'La cuenta no existe o ya se eliminó.');
    expect($sinCuenta->fresh()->state)->toBe(LandingRequest::NUEVA);

    $vecino = Personas::con(1);
    app(BajaDeLaCuenta::class)->anonimizar($vecino);
    $otra = pedidoDeEliminar(null, 'SOL-2099-00102');
    $this->postJson("/v1/admin/solicitudes/{$otra->id}/eliminar-cuenta", ['user_id' => $vecino->getKey()])
        ->assertStatus(422)->assertJsonPath('message', 'La cuenta no existe o ya se eliminó.');
});

it('no toca cuentas del equipo ni solicitudes que no son de eliminar', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema']));

    $equipo = Personas::con(4, ['area' => 'calidad']);
    $s = pedidoDeEliminar($equipo->email);
    $this->postJson("/v1/admin/solicitudes/{$s->id}/eliminar-cuenta")->assertStatus(422);

    $vecino = Personas::con(1);
    $otra = pedidoDeEliminar($vecino->email, 'SOL-2099-00103');
    $otra->forceFill(['type' => 'vecino'])->save();
    $this->postJson("/v1/admin/solicitudes/{$otra->id}/eliminar-cuenta")->assertStatus(422);

    expect(DB::table('users')->whereIn('id', [$equipo->getKey(), $vecino->getKey()])->whereNotNull('deleted_at')->count())
        ->toBe(0);
});
