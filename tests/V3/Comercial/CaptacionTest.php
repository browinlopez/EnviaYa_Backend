<?php

declare(strict_types=1);

use App\Models\Comercial\Prospect;
use App\Models\Marketing\Promoter;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Services\Ajustes;
use App\Services\Comercial\Captacion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function comoAreaComercial(string $area): User
{
    $u = Personas::con(4, ['area' => $area]);
    Sanctum::actingAs($u);

    return $u;
}

/** @return array{0: User, 1: Promoter} el impulsador con su cuenta del panel, ya en la sesión */
function impulsadorEnCampo(string $codigo = 'IMP901'): array
{
    $u = comoAreaComercial('impulsadores');

    return [$u, Promoter::create(['name' => 'Ana Impulsa', 'code' => $codigo, 'status' => 1, 'user_id' => $u->getKey()])];
}

function compradorConCelular(string $celular, ?string $creado = null): User
{
    $u = Personas::con(1);
    $u->forceFill(['phone' => $celular] + ($creado ? ['created_at' => $creado] : []))->save();

    return $u->fresh();
}

function captar(string $celular = '3015550001', array $mas = [])
{
    return test()->postJson('/v1/admin/comercial/captacion', $mas + ['name' => 'Vecino Nuevo', 'phone' => $celular, 'data_consent' => true]);
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('sin la autorización de datos no se capta a nadie', function () {
    impulsadorEnCampo();

    captar('3015550001', ['data_consent' => false])->assertStatus(422)->assertJsonValidationErrors('data_consent');
    expect(Prospect::count())->toBe(0);
});

it('el celular se guarda en diez dígitos y repetirlo no crea otro prospecto', function () {
    [, $impulsador] = impulsadorEnCampo();

    $id = captar('+57 301 555-0001')->assertCreated()
        ->assertJsonPath('duplicado', false)
        ->assertJsonPath('prospecto.phone', '3015550001')
        ->assertJsonPath('prospecto.promoter_id', $impulsador->id)
        ->json('prospecto.id');

    captar('3015550001')->assertCreated()->assertJsonPath('duplicado', true)->assertJsonPath('prospecto.id', $id);
    expect(Prospect::count())->toBe(1)
        ->and(DB::table('prospect_events')->where('prospect_id', $id)->where('type', 'visita')->count())->toBe(1);

    captar('12345')->assertStatus(422)->assertJsonValidationErrors('phone');
});

it('a quien ya tiene cuenta no se le capta', function () {
    compradorConCelular('3015550001');
    impulsadorEnCampo();

    captar('3015550001')->assertStatus(422)->assertJsonValidationErrors('phone');
});

it('al registrarse con el mismo celular se convierte y se paga una sola vez, sin código', function () {
    [, $impulsador] = impulsadorEnCampo();
    Ajustes::guardar(['operacion.comision_impulsador' => 2500], null);
    $id = captar()->json('prospecto.id');

    $this->postJson('/v1/register', [
        'name' => 'Vecino Nuevo', 'email' => 'vecino.nuevo.'.uniqid().'@gmail.com', 'phone' => '3015550001',
        'password' => 'Clave-Segura-2026', 'password_confirmation' => 'Clave-Segura-2026',
        'belongs_to_complex' => false, 'consentimiento' => true, 'politica_version' => '1',
    ])->assertSuccessful();

    $prospecto = Prospect::findOrFail($id);
    expect($prospecto->stage)->toBe('registrado')
        ->and($prospecto->converted_user_id)->not->toBeNull()
        ->and($prospecto->registered_at)->not->toBeNull();

    $pago = DB::table('promoter_downloads')->where('user_id', $prospecto->converted_user_id)->get();
    expect($pago)->toHaveCount(1)
        ->and($pago[0]->via)->toBe('telefono')
        ->and((int) $pago[0]->amount)->toBe(2500)
        ->and((int) $pago[0]->promoter_id)->toBe($impulsador->id);
});

it('si escribió un código, ese es el que se paga y el prospecto igual se convierte', function () {
    impulsadorEnCampo();
    $otro = Promoter::create(['name' => 'Beto', 'code' => 'IMP902', 'status' => 1]);
    $id = captar()->json('prospecto.id');

    $u = compradorConCelular('3015550001');
    Promoter::atribuir('IMP902', $u->getKey());
    app(Captacion::class)->convertirPorRegistro($u);

    expect(Prospect::findOrFail($id)->stage)->toBe('registrado')
        ->and(DB::table('promoter_downloads')->where('user_id', $u->getKey())->pluck('promoter_id')->all())->toBe([$otro->id]);
});

it('fuera de la vigencia no se convierte ni se paga', function () {
    impulsadorEnCampo();
    $id = captar()->json('prospecto.id');
    Prospect::whereKey($id)->update(['captured_at' => now()->subDays(61)]);

    app(Captacion::class)->convertirPorRegistro(compradorConCelular('3015550001'));

    expect(Prospect::findOrFail($id)->stage)->toBe('captado')
        ->and(DB::table('promoter_downloads')->count())->toBe(0);
});

it('la primera compra lo pasa a activo y la segunda no lo toca', function () {
    impulsadorEnCampo();
    $id = captar()->json('prospecto.id');
    $u = compradorConCelular('3015550001');
    app(Captacion::class)->convertirPorRegistro($u);

    $venta = (new OrdersSales)->forceFill([
        'buyer_id' => DB::table('buyers')->where('user_id', $u->getKey())->value('id'), 'completed_at' => now(),
    ]);
    app(Captacion::class)->marcarPrimeraCompra($venta);
    app(Captacion::class)->marcarPrimeraCompra($venta);

    expect(Prospect::findOrFail($id)->stage)->toBe('activo')
        ->and(DB::table('prospect_events')->where('prospect_id', $id)->where('to_stage', 'activo')->count())->toBe(1);
});

it('emparejar reconoce a quien agregó el celular después y se puede repetir', function () {
    impulsadorEnCampo();
    $id = captar()->json('prospecto.id');
    $u = compradorConCelular('3015550001');

    $this->artisan('comercial:emparejar')->assertSuccessful();
    $this->artisan('comercial:emparejar')->assertSuccessful();

    expect((int) Prospect::findOrFail($id)->converted_user_id)->toBe((int) $u->getKey())
        ->and(DB::table('promoter_downloads')->where('user_id', $u->getKey())->count())->toBe(1);
});

it('el impulsador solo ve lo suyo y nada más del panel', function () {
    impulsadorEnCampo();
    captar('3015550001', ['notes' => 'Dato de Ana']);

    impulsadorEnCampo('IMP902');
    $r = $this->getJson('/v1/admin/comercial/captacion/mias')->assertOk()->assertJsonPath('impulsador.codigo', 'IMP902');
    expect($r->json('captaciones'))->toBe([]);

    // Capta a la misma persona: se entera de que ya estaba, no de lo que anotó la otra.
    $r = captar('3015550001')->assertCreated()->assertJsonPath('duplicado', true);
    expect($r->json('prospecto'))->not->toHaveKey('notes');

    foreach (['comercial/resumen', 'comercial/prospectos', 'comercial/asesores', 'impulsadores', 'marketing/referidos', 'reports/commercial', 'reports/financial', 'users', 'orders'] as $ruta) {
        $this->getJson("/v1/admin/{$ruta}")->assertForbidden();
    }
});

it('el impulsador apagado no capta', function () {
    [, $impulsador] = impulsadorEnCampo();
    $impulsador->update(['status' => 0]);

    captar()->assertForbidden();
});

it('el asesor solo ve los que tiene asignados o captó, y no reparte ni ve reportes', function () {
    impulsadorEnCampo();
    $ajeno = captar('3015550001')->json('prospecto.id');
    $suyo = captar('3015550002')->json('prospecto.id');

    $asesor = comoAreaComercial('asesores_comerciales');
    comoAreaComercial('comercial');
    $this->putJson("/v1/admin/comercial/prospectos/{$suyo}", ['assigned_to' => $asesor->getKey()])->assertOk()
        ->assertJsonPath('prospecto.assigned_to', $asesor->getKey());
    $this->getJson('/v1/admin/comercial/prospectos')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('summary.por_etapa.captado', 2);

    Sanctum::actingAs($asesor);
    $this->getJson('/v1/admin/comercial/prospectos')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $suyo)->assertJsonPath('summary.total', 1);
    $this->getJson("/v1/admin/comercial/prospectos/{$ajeno}")->assertNotFound();
    $this->putJson("/v1/admin/comercial/prospectos/{$ajeno}", ['stage' => 'contactado'])->assertNotFound();
    $this->putJson("/v1/admin/comercial/prospectos/{$suyo}", ['assigned_to' => null])->assertForbidden();
    $this->putJson("/v1/admin/comercial/prospectos/{$suyo}", ['stage' => 'contactado'])->assertOk()->assertJsonPath('prospecto.stage', 'contactado');
    $this->postJson("/v1/admin/comercial/prospectos/{$suyo}/eventos", ['type' => 'llamada', 'note' => 'Le interesa.'])->assertCreated();
    expect($this->getJson("/v1/admin/comercial/prospectos/{$suyo}")->assertOk()->json('eventos'))->toHaveCount(3);

    foreach (['comercial/resumen', 'reports/commercial', 'reports/commercial/excel', 'impulsadores', 'marketing/referidos'] as $ruta) {
        $this->getJson("/v1/admin/{$ruta}")->assertForbidden();
    }
});

it('registrado y activo de un comprador no se ponen a mano', function () {
    comoAreaComercial('comercial');
    $base = ['name' => 'X', 'data_consent' => true];
    $comprador = $this->postJson('/v1/admin/comercial/prospectos', $base + ['phone' => '3015550001'])->assertCreated()->json('prospecto.id');
    $tienda = $this->postJson('/v1/admin/comercial/prospectos', $base + ['kind' => 'tienda'])->assertCreated()->json('prospecto.id');

    $this->putJson("/v1/admin/comercial/prospectos/{$comprador}", ['stage' => 'activo'])->assertStatus(422)->assertJsonValidationErrors('stage');
    $this->putJson("/v1/admin/comercial/prospectos/{$tienda}", ['stage' => 'activo'])->assertOk();
});

it('la gerencia comercial ve el tablero y solo el reporte comercial', function () {
    impulsadorEnCampo();
    captar('3015550001');
    captar('3015550002');
    app(Captacion::class)->convertirPorRegistro(compradorConCelular('3015550001'));

    comoAreaComercial('comercial');
    $this->getJson('/v1/admin/comercial/resumen')->assertOk()
        ->assertJsonPath('cifras.captados', 2)
        ->assertJsonPath('cifras.registrados', 1)
        ->assertJsonPath('cifras.conversion', 50)
        ->assertJsonPath('impulsadores.0.codigo', 'IMP901')
        ->assertJsonCount(30, 'serie')
        ->assertJsonPath('serie.29.captados', 2);
    $this->getJson('/v1/admin/reports/commercial')->assertOk()->assertJsonPath('captacion.cifras.captados', 2);
    $this->get('/v1/admin/reports/commercial/excel')->assertOk();
    $this->getJson('/v1/admin/impulsadores')->assertOk()
        ->assertJsonPath('impulsadores.0.captados', 2)->assertJsonPath('impulsadores.0.registrados_telefono', 1)->assertJsonPath('impulsadores.0.conversion', 50);
    $this->getJson('/v1/admin/impulsadores?desde=2020-01-01&hasta=2020-01-31')->assertOk()->assertJsonPath('impulsadores.0.downloads', 0);
    $this->getJson('/v1/admin/marketing/referidos?desde=2020-01-01&hasta=2020-01-31')->assertOk();

    foreach (['reports/financial', 'reports/financial/excel', 'reports/operational', 'reports-metas', 'reports-desglose', 'reports-informe?formato=xlsx&seccion=financial'] as $ruta) {
        $this->getJson("/v1/admin/{$ruta}")->assertForbidden();
    }
});

it('las demás áreas no entran a lo comercial y conservan sus reportes', function () {
    comoAreaComercial('contabilidad');

    $this->getJson('/v1/admin/reports/financial')->assertOk();
    $this->getJson('/v1/admin/comercial/resumen')->assertForbidden();
    $this->getJson('/v1/admin/comercial/prospectos')->assertForbidden();
    captar()->assertForbidden();
});

it('dar acceso crea la cuenta del impulsador una sola vez', function () {
    comoAreaComercial('comercial');
    $p = Promoter::create(['name' => 'Ana', 'code' => 'IMP903', 'status' => 1]);
    $correo = 'imp.'.uniqid().'@gmail.com';

    $id = $this->postJson("/v1/admin/impulsadores/{$p->id}/acceso", ['email' => $correo, 'password' => 'secreta1'])->assertCreated()->json('user_id');
    $this->postJson("/v1/admin/impulsadores/{$p->id}/acceso", ['email' => 'otro.'.$correo, 'password' => 'secreta1'])->assertStatus(422);

    Sanctum::actingAs(User::findOrFail($id));
    captar()->assertCreated()->assertJsonPath('prospecto.promoter_id', $p->id);
    $this->getJson('/v1/admin/impulsadores')->assertForbidden();
});

it('una solicitud de la web pasa a prospecto una sola vez y con autorización', function () {
    comoAreaComercial('comercial');
    $solicitud = fn (array $mas) => DB::table('landing_requests')->insertGetId($mas + [
        'code' => 'SOL-'.uniqid(), 'type' => 'business', 'name' => 'Tienda La Esquina', 'contact' => '301 555 0009',
        'status' => 0, 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = $solicitud([]);
    $this->postJson("/v1/admin/comercial/prospectos/desde-solicitud/{$id}")->assertCreated()
        ->assertJsonPath('prospecto.kind', 'tienda')->assertJsonPath('prospecto.source', 'web')->assertJsonPath('prospecto.phone', '3015550009');
    $this->postJson("/v1/admin/comercial/prospectos/desde-solicitud/{$id}")->assertStatus(422);
    $this->postJson('/v1/admin/comercial/prospectos/desde-solicitud/'.$solicitud(['accepted_at' => null]))->assertStatus(422);
    $this->postJson('/v1/admin/comercial/prospectos/desde-solicitud/'.$solicitud(['type' => 'courier']))->assertStatus(422);
});

it('el impulsador anota una tienda o un conjunto desde el celular, sin teléfono obligatorio', function () {
    [, $impulsador] = impulsadorEnCampo();

    $tienda = $this->postJson('/v1/admin/comercial/captacion', [
        'kind' => 'tienda', 'name' => 'Don Pedro', 'business_name' => 'Minimercado La 80', 'data_consent' => true,
    ])->assertCreated()->json('prospecto.id');
    $conjunto = $this->postJson('/v1/admin/comercial/captacion', [
        'kind' => 'conjunto', 'name' => 'Administración', 'phone' => '6011234567', 'data_consent' => true,
    ])->assertCreated()->json('prospecto.id');

    expect(Prospect::find($tienda))->kind->toBe('tienda')->business_name->toBe('Minimercado La 80')
        ->promoter_id->toBe($impulsador->id)
        ->and(Prospect::find($conjunto)->kind)->toBe('conjunto');
});
