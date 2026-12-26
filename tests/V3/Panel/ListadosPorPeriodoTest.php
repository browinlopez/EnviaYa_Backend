<?php

declare(strict_types=1);

// Listados del panel por periodo: `desde`/`hasta` (alias `from`/`to`), inclusivos y validados.

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function registradoEl(string $cuando): int
{
    $u = Personas::con(1);
    DB::table('users')->where('id', $u->getKey())->update(['created_at' => $cuando]);

    return (int) $u->getKey();
}

it('usuarios: el periodo filtra por fecha de registro e incluye el último día entero', function () {
    $dentro = registradoEl('2020-03-10 08:00:00');
    $ultimoDia = registradoEl('2020-03-31 23:30:00');
    $fuera = registradoEl('2020-04-01 00:00:00');
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson('/v1/admin/users?desde=2020-03-01&hasta=2020-03-31')->assertOk()->json('data'))
        ->pluck('user_id')->map(fn ($i) => (int) $i);

    expect($ids)->toContain($dentro, $ultimoDia)->not->toContain($fuera);
});

it('usuarios: paginado devuelve el periodo en meta y acepta from/to como alias', function () {
    $dentro = registradoEl('2020-03-10 08:00:00');
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/users?page=1&per_page=100&from=2020-03-01&to=2020-03-31')->assertOk();

    expect($r->json('meta.periodo'))->toBe(['desde' => '2020-03-01', 'hasta' => '2020-03-31'])
        ->and(collect($r->json('data'))->pluck('user_id')->map(fn ($i) => (int) $i))->toContain($dentro);
    expect($this->getJson('/v1/admin/users?page=1')->json('meta.periodo'))->toBeNull();
});

it('usuarios: solo desde o solo hasta también filtran', function () {
    $viejo = registradoEl('2019-01-01 10:00:00');
    Sanctum::actingAs(Personas::con(4));

    $hasta = collect($this->getJson('/v1/admin/users?hasta=2019-01-01')->json('data'))->pluck('user_id')->map(fn ($i) => (int) $i);
    $desde = collect($this->getJson('/v1/admin/users?desde=2019-01-02')->json('data'))->pluck('user_id')->map(fn ($i) => (int) $i);

    expect($hasta)->toContain($viejo)->and($desde)->not->toContain($viejo);
});

it('negocios: el periodo filtra por fecha de alta', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['created_at' => '2020-05-05 12:00:00']);
    Sanctum::actingAs(Personas::con(4));

    $en = fn (string $q) => collect($this->getJson('/v1/admin/businesses?'.$q)->assertOk()->json())
        ->pluck('busines_id')->map(fn ($i) => (int) $i);

    expect($en('desde=2020-05-01&hasta=2020-05-31'))->toContain((int) $e->negocio->id)
        ->and($en('desde=2020-06-01'))->not->toContain((int) $e->negocio->id);
});

it('auditoría: el periodo filtra por fecha del evento y sale en meta', function () {
    $admin = Personas::con(4);
    $fila = fn (string $cuando) => DB::table('audit.audits')->insertGetId([
        'user_type' => User::class, 'user_id' => $admin->getKey(), 'event' => 'updated',
        'auditable_type' => User::class, 'auditable_id' => $admin->getKey(),
        'old_values' => '{}', 'new_values' => '{}', 'created_at' => $cuando,
    ]);
    $dentro = $fila('2020-02-02 09:00:00');
    $fuera = $fila('2020-02-03 00:00:00');
    Sanctum::actingAs($admin);

    $r = $this->getJson('/v1/admin/audits?page=1&per_page=100&desde=2020-02-01&hasta=2020-02-02')->assertOk();
    $ids = collect($r->json('data'))->pluck('id')->map(fn ($i) => (int) $i);

    expect($ids)->toContain($dentro)->not->toContain($fuera)
        ->and($r->json('meta.periodo.hasta'))->toBe('2020-02-02');
});

it('efectivo: el periodo filtra las entregas por su fecha', function () {
    $e = Pedidos::armar();
    $entrega = fn (string $cuando) => DB::table('cash_deposits')->insertGetId([
        'courier_id' => Flota::domiId($e->domi), 'channel' => 'store_counter', 'business_id' => $e->negocio->id,
        'amount' => 500, 'idempotency_key' => (string) Str::uuid(), 'status' => 'pending', 'deposited_at' => $cuando,
    ]);
    $dentro = $entrega('2020-08-15 10:00:00');
    $fuera = $entrega('2020-09-01 10:00:00');
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson('/v1/admin/cash-deposits?desde=2020-08-01&hasta=2020-08-31')->assertOk()->json('data'))
        ->pluck('id')->map(fn ($i) => (int) $i);

    expect($ids)->toContain($dentro)->not->toContain($fuera);
});

it('liquidaciones: el periodo filtra por la fecha en que se generó el corte', function () {
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', ['type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy])
        ->assertCreated()->json('id');

    $ids = fn (string $q) => collect($this->getJson('/v1/admin/settlements?'.$q)->assertOk()->json('data'))->pluck('id')->map(fn ($i) => (int) $i);

    expect($ids("desde={$hoy}&hasta={$hoy}"))->toContain($liq)
        ->and($ids('desde=2099-01-01'))->not->toContain($liq);
});

it('anunciantes: el periodo filtra por fecha de creación', function () {
    $anunciante = fn (string $nombre, string $cuando) => DB::table('advertisers')->insertGetId([
        'name' => $nombre, 'status' => 1, 'created_at' => $cuando, 'updated_at' => $cuando,
    ]);
    $dentro = $anunciante('Panadería de marzo', '2020-03-15 10:00:00');
    $fuera = $anunciante('Panadería de abril', '2020-04-15 10:00:00');
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson('/v1/admin/marketing/advertisers?desde=2020-03-01&hasta=2020-03-31')->assertOk()->json())
        ->pluck('id')->map(fn ($i) => (int) $i);

    expect($ids)->toContain($dentro)->not->toContain($fuera);
});

it('fallos: el resumen agrupado respeta el periodo en vez de los últimos 7 días', function () {
    $fallo = fn (string $mensaje, string $cuando) => DB::table('client_errors')->insert([
        'platform' => 'android', 'app_version' => '1.4.0', 'screen' => 'Carrito',
        'message' => $mensaje, 'stack_trace' => 'at Carrito', 'created_at' => $cuando,
    ]);
    $fallo('Fallo viejo de marzo', '2020-03-15 10:00:00');
    $fallo('Fallo de abril', '2020-04-15 10:00:00');
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/fallos/resumen?desde=2020-03-01&hasta=2020-03-31')->assertOk();
    $mensajes = collect($r->json('grupos'))->pluck('mensaje');

    expect($mensajes)->toContain('Fallo viejo de marzo')->not->toContain('Fallo de abril')
        ->and($r->json('total'))->toBe(1)
        ->and($this->getJson('/v1/admin/fallos/resumen')->json('periodo'))->toBeNull();
});

it('preórdenes: con desde/hasta el resumen manda sobre el selector de días', function () {
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/preordenes/resumen?days=7&desde=2020-03-01&hasta=2020-03-31')->assertOk();

    expect($r->json('periodo'))->toBe(['desde' => '2020-03-01', 'hasta' => '2020-03-31'])
        ->and($r->json('creadas'))->toBe(0);
});

it('rechaza con 422 un formato inválido o un hasta anterior al desde', function (string $ruta) {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson("{$ruta}?desde=ayer")->assertStatus(422)->assertJsonValidationErrors('desde');
    $this->getJson("{$ruta}?desde=2020-02-30")->assertStatus(422)->assertJsonValidationErrors('desde');
    $this->getJson("{$ruta}?desde=2020-03-10&hasta=2020-03-01")->assertStatus(422)->assertJsonValidationErrors('hasta');
})->with(['/v1/admin/users', '/v1/admin/businesses', '/v1/admin/audits', '/v1/admin/settlements', '/v1/admin/complexes', '/v1/admin/chats', '/v1/admin/marketing/advertisers', '/v1/admin/fallos/resumen']);
