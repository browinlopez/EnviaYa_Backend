<?php

declare(strict_types=1);

use App\Console\Commands\CuentasDePruebaV3;
use App\Models\Business;
use App\Models\User;
use App\Services\NegocioDelUsuario;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el dueño entra a su panel; con X-Negocio elige entre sus locales y nunca el de otro', function () {
    [$dueno, $primera] = Tiendas::conDueno(['name' => 'AAA Local V3']);
    $segunda = Tiendas::crear(['name' => 'BBB Local V3', 'NIT' => '901333444']);
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $segunda->getKey());
    [, $ajena] = Tiendas::conDueno(['name' => 'Ajena V3']);

    Sanctum::actingAs($dueno->fresh());
    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('business.busines_id', (int) $primera->getKey())
        ->assertJsonPath('businesses.1.busines_id', (int) $segunda->getKey())
        ->assertJsonCount(2, 'businesses')
        ->assertJsonPath('stats.nuevos', 0)->assertJsonPath('role', 'tendero');

    $this->getJson('/v1/negocio/me', ['X-Negocio' => (string) $segunda->getKey()])->assertOk()
        ->assertJsonPath('business.busines_id', (int) $segunda->getKey())
        ->assertJsonPath('business.NIT', '901333444');

    $this->getJson('/v1/negocio/me', ['X-Negocio' => (string) $ajena->getKey()])->assertForbidden()
        ->assertJsonPath('message', 'Ese negocio no es tuyo.');
    $this->putJson('/v1/negocio/me', ['name' => 'Robada'], ['X-Negocio' => (string) $ajena->getKey()])
        ->assertForbidden();
    $this->putJson('/v1/businesses/update', ['busines_id' => $ajena->getKey(), 'name' => 'Robada'])->assertForbidden();
    $this->postJson('/v1/negocio/clientes/'.Personas::con(1)->getKey(), [], ['X-Negocio' => (string) $ajena->getKey()])
        ->assertForbidden();

    $this->putJson('/v1/negocio/me', ['name' => 'BBB Renombrado V3', 'razonSocial_DCD' => 'Locales SAS'],
        ['X-Negocio' => (string) $segunda->getKey()])->assertOk()
        ->assertJsonPath('business.razonSocial_DCD', 'Locales SAS');
    $this->putJson('/v1/negocio/me/recibiendo', ['accepting_orders' => false])->assertOk()
        ->assertJsonPath('business.accepting_orders', false);

    expect(Business::find($ajena->getKey())->name)->toBe('Ajena V3')
        ->and(Business::find($primera->getKey())->accepting_orders)->toBeFalse();
});

it('la tienda vincula a un domiciliario y él la ve en su login', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $domi = Personas::con(3);
    $courierId = (int) DB::table('couriers')->where('user_id', $domi->getKey())->value('id');

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/domiciliarios/buscar?q='.urlencode($domi->email))->assertOk()
        ->assertJsonPath('data.domiciliary_id', $courierId)->assertJsonPath('data.ya_es_tuyo', false);
    $this->postJson('/v1/negocio/domiciliarios', ['domiciliary_id' => $courierId, 'q' => $domi->email])
        ->assertCreated();
    $this->getJson('/v1/negocio/domiciliarios/buscar?q='.urlencode($domi->email))
        ->assertJsonPath('data.ya_es_tuyo', true);

    expect($negocio->fresh()->domiciliaries->pluck('domiciliary_id')->all())->toBe([$courierId]);

    $suyo = $this->postJson('/v1/login', ['email' => $domi->email, 'password' => Personas::CLAVE])
        ->assertOk()->json('user.domiciliary.businesses.0');
    expect($suyo['busines_id'])->toBe((int) $negocio->getKey())
        ->and(array_keys($suyo['pivot']))->toEqualCanonicalizing(['domiciliary_id', 'busines_id', 'state']);

    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/domiciliarios', [
        'name' => 'Nuevo Domi V3', 'document' => '1.010.222.333', 'phone' => '310 000 0000',
        'email' => 'nuevo-domi-v3@vecipaya.test', 'password' => 'clave-inicial-1',
    ])->assertCreated();

    $nuevo = User::where('email', 'nuevo-domi-v3@vecipaya.test')->firstOrFail();
    expect($nuevo->rol)->toBe(3)
        ->and($nuevo->domiciliary->registrado_por_negocio)->toBe((int) $negocio->getKey())
        ->and(DB::table('business_couriers')->where('business_id', $negocio->getKey())->count())->toBe(2);
});

it('las cuentas de prueba dejan a la tendera con su tienda en Bogotá y al domiciliario vinculado', function () {
    config(['database.v3_clave_de_prueba' => 'una-clave-de-prueba-larga']);

    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();
    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    $tiendas = Business::where('name', CuentasDePruebaV3::NEGOCIO)->get();
    $tienda = $tiendas->first();
    $tendera = User::where('email', 'negocio@vecipaya.test')->firstOrFail();
    $domi = User::where('email', 'domiciliario@vecipaya.test')->firstOrFail();

    expect($tiendas)->toHaveCount(1)
        ->and($tienda->type)->toBe(1)
        ->and((float) $tienda->latitude)->toBe(4.60971)
        ->and($tienda->organization_id)->not->toBeNull()
        ->and($tendera->rol)->toBe(2)
        ->and(app(NegocioDelUsuario::class)->negociosDe((int) $tendera->getKey())->pluck('id')->all())
        ->toBe([(int) $tienda->getKey()])
        ->and($domi->domiciliary->businesses->pluck('id')->all())->toBe([(int) $tienda->getKey()]);
});
