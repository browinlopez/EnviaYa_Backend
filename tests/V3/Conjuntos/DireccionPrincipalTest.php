<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Donde vive es una sola dirección; las demás son lugares a donde pide y no la vuelven residente.
function direccionNueva(Conjunto $c, string $torre, string $apto, array $mas = []): array
{
    return $mas + [
        'address' => 'Calle 80 # 10-20', 'complex_id' => $c->id, 'tower' => $torre, 'apartment' => $apto,
        'latitude' => 4.65, 'longitude' => -74.05,
    ];
}

function principales(User $u): array
{
    return DB::table('user_addresses')->where('user_id', $u->getKey())->where('status', 1)->where('is_primary', true)
        ->pluck('id')->map(fn ($id) => (int) $id)->all();
}

function estadoAbierto(User $u): ?string
{
    return DB::table('complex_unit_memberships')->where('user_id', $u->getKey())->whereNull('ended_at')->value('confirmation_status');
}

beforeEach(fn () => Queue::fake());

it('guardar la dirección de otra persona en un conjunto no abre residencia ni avisa al administrador', function () {
    $c = Conjunto::armar();
    $persona = Personas::con(1);
    Sanctum::actingAs($persona);

    $casa = $this->postJson('/v1/users/addresses/add', ['address' => 'Calle 1 # 2-3', 'en_conjunto' => false])
        ->assertCreated()->json('address_id');
    $mama = $this->postJson('/v1/users/addresses/add', direccionNueva($c, '3', '502'))->assertCreated()->json('address_id');

    expect(principales($persona))->toBe([$casa])
        ->and(Conjunto::residencias($persona))->toBe([])
        ->and(DB::table('notifications')->where('user_id', $c->dueno->getKey())->where('type', 'residente_por_confirmar')->count())->toBe(0);

    $lista = collect($this->postJson('/v1/users/addresses')->assertOk()->json())->keyBy('address_id');
    expect($lista[$casa]['is_primary'])->toBeTrue()
        ->and($lista[$mama]['is_primary'])->toBeFalse()
        ->and($lista[$mama]['complex_id'])->toBe($c->id)
        ->and($lista[$mama]['residency_state'])->toBeNull();
});

it('cambiar dónde vive cierra la anterior y la nueva queda por confirmar; volver también pide confirmación', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $primera = principales($vecina)[0];
    $otra = $c->direccion($vecina, '1', '101')->address_id;
    expect(estadoAbierto($vecina))->toBe('confirmed');

    Sanctum::actingAs($vecina);
    $this->postJson("/v1/users/addresses/{$otra}/principal")->assertOk()->assertJsonPath('residency_state', 'pendiente');
    expect(principales($vecina))->toBe([$otra])
        ->and(array_column(Conjunto::residencias($vecina), 'apto'))->toBe(['101']);

    $this->postJson("/v1/users/addresses/{$primera}/principal")->assertOk()->assertJsonPath('residency_state', 'pendiente');
    expect(principales($vecina))->toBe([$primera])
        // Uno al mudarse y otro al volver: cada solicitud nueva se le dice al administrador.
        ->and(DB::table('notifications')->where('user_id', $c->dueno->getKey())->where('type', 'residente_por_confirmar')->count())->toBe(3);
});

it('repetir la misma principal no cierra la residencia confirmada', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');

    Sanctum::actingAs($vecina);
    $this->postJson('/v1/users/addresses/'.principales($vecina)[0].'/principal')->assertOk()
        ->assertJsonPath('residency_state', 'confirmada');
    expect(Conjunto::residencias($vecina, abiertas: false))->toBe([]);
});

it('nadie marca la dirección de otro ni una que ya borró', function () {
    $c = Conjunto::armar();
    $ajena = principales($c->vecino('3', '502'))[0];
    $persona = Personas::con(1);
    $borrada = $c->direccion($persona, '1', '101');
    $borrada->update(['state' => 0]);

    Sanctum::actingAs($persona);
    $this->postJson("/v1/users/addresses/{$ajena}/principal")->assertNotFound();
    $this->postJson("/v1/users/addresses/{$borrada->address_id}/principal")->assertNotFound();
    expect(principales($persona))->toBe([]);
});

it('editar la principal conserva la marca, y la confirmación si es el mismo apartamento', function (bool $enUnPaso) {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $c->direccion($vecina, '4', '401');
    Sanctum::actingAs($vecina);

    $editar = function (string $torre, string $apto) use ($c, $vecina, $enUnPaso): int {
        $vieja = principales($vecina)[0];
        $nueva = $this->postJson('/v1/users/addresses/add', direccionNueva($c, $torre, $apto, $enUnPaso ? ['reemplaza_a' => $vieja] : []))
            ->assertCreated()->json('address_id');
        if (! $enUnPaso) {
            $this->deleteJson("/v1/users/addresses/{$vieja}")->assertOk();
        }
        expect(UserAddress::find($vieja)->state)->toBe(0);

        return $nueva;
    };

    $nueva = $editar('3', '502');
    expect(principales($vecina))->toBe([$nueva])->and(estadoAbierto($vecina))->toBe('confirmed');

    $nueva = $editar('3', '503');
    expect(principales($vecina))->toBe([$nueva])->and(estadoAbierto($vecina))->toBe('pending');
})->with(['la app nueva, en un paso' => true, 'la app publicada, en dos pasos' => false]);

it('editar otro lugar no toca dónde vive', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $casa = principales($vecina);
    $otra = $c->direccion($vecina, '4', '401')->address_id;

    Sanctum::actingAs($vecina);
    $this->postJson('/v1/users/addresses/add', direccionNueva($c, '4', '402', ['reemplaza_a' => $otra]))->assertCreated();
    expect(principales($vecina))->toBe($casa)->and(estadoAbierto($vecina))->toBe('confirmed');
});

it('borrar la principal no convierte en su casa el otro lugar que quedaba', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $c->direccion($vecina, '4', '401');

    Sanctum::actingAs($vecina);
    $this->deleteJson('/v1/users/addresses/'.principales($vecina)[0])->assertOk();
    expect(principales($vecina))->toBe([])->and(Conjunto::residencias($vecina))->toBe([]);
});

it('la base no admite dos principales activas de la misma persona', function () {
    $c = Conjunto::armar();
    $vecina = $c->vecino('3', '502');
    $otra = $c->direccion($vecina, '4', '401')->address_id;

    DB::table('user_addresses')->where('id', $otra)->update(['is_primary' => true]);
})->throws(UniqueConstraintViolationException::class);

it('las cifras cuentan solo confirmados y dicen cuántos esperan', function () {
    $c = Conjunto::armar();
    $c->vecino('2', '201');
    $c->vecino('2', '202', confirmado: false);
    $c->vecino('4', '401', confirmado: false);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/me')->assertOk()->assertJsonPath('stats.residentes', 1);
    $r = $this->getJson('/v1/conjunto/residentes')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('por_confirmar', 2)->assertJsonPath('resumen.unidades_con_uno', 1);
    expect(collect($r->json('data'))->pluck('por_confirmar', 'tower')->all())->toBe(['2' => 1, '4' => 1])
        ->and(collect($r->json('data'))->pluck('residentes', 'tower')->all())->toBe(['2' => 1, '4' => 0]);
});

it('el reporte interno del conjunto cuenta el pedido que llega ahí aunque quien pide viva en otra parte', function () {
    $c = Conjunto::armar();
    $p = Pedidos::armar();
    $p->direccion = $c->direccion($p->vecino, '1', '101');
    $p->direccion->update(['latitude' => $p->negocio->latitude, 'longitude' => $p->negocio->longitude]);
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated();
    expect(Conjunto::residencias($p->vecino))->toBe([]);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/reports/operational?complex_id='.$c->id)->assertOk()->assertJsonPath('totals.total_orders', 1);
});

it('la migración elige la principal de quien ya estaba registrado, y repetirla no cambia nada', function () {
    $c = Conjunto::armar();
    $abrir = function (User $u, UserAddress $d, string $estado, ?string $cuando = null) {
        DB::table('complex_unit_memberships')->where('user_id', $u->getKey())->where('complex_unit_id', $d->complex_unit_id)->delete();
        DB::table('complex_unit_memberships')->insert([
            'complex_unit_id' => $d->complex_unit_id, 'user_id' => $u->getKey(), 'role' => 'resident',
            'started_at' => '2026-10-01', 'confirmation_status' => $estado, 'reviewed_at' => $cuando,
        ]);
    };
    // Una confirmada y otro lugar.
    $ana = Personas::con(1);
    [$a1, $a2] = [$c->direccion($ana, '1', '101'), $c->direccion($ana, '1', '102')];
    // Dos confirmadas: manda la última.
    $beto = Personas::con(1);
    [$b1, $b2] = [$c->direccion($beto, '2', '201'), $c->direccion($beto, '2', '202')];
    // Una sola, sin confirmar.
    $caro = Personas::con(1);
    $c1 = $c->direccion($caro, '3', '301');
    // Varias sin confirmar.
    $dani = Personas::con(1);
    [$d1, $d2] = [$c->direccion($dani, '4', '401'), $c->direccion($dani, '4', '402')];

    DB::table('user_addresses')->update(['is_primary' => false]);
    $abrir($ana, $a1, 'pending');
    $abrir($ana, $a2, 'confirmed', '2026-11-01');
    $abrir($beto, $b1, 'confirmed', '2026-12-01');
    $abrir($beto, $b2, 'confirmed', '2026-11-01');
    $abrir($caro, $c1, 'pending');
    $abrir($dani, $d1, 'pending');
    $abrir($dani, $d2, 'pending');

    $foto = fn () => collect([$ana, $beto, $caro, $dani])->map(fn ($u) => [
        principales($u), array_column(Conjunto::residencias($u), 'apto'), estadoAbierto($u),
    ])->all();
    $migracion = require database_path('migrations_v3/2027_01_14_100100_elegir_la_direccion_principal.php');
    $migracion->up();
    $una = $foto();

    expect($una)->toBe([
        [[$a2->address_id], ['102'], 'confirmed'],
        [[$b1->address_id], ['201'], 'confirmed'],
        [[$c1->address_id], ['301'], 'pending'],
        [[], [], null],
    ]);
    $migracion->up();
    expect($foto())->toBe($una);
});
