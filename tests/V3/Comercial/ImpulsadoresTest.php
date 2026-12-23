<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Marketing\Promoter;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

function comoTecnologia(): void
{
    Sanctum::actingAs(Personas::con(4, ['area' => 'sistema', 'nivel' => Area::NIVEL_GESTOR]));
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('al crear un impulsador se le genera un código único', function () {
    comoTecnologia();

    $code = $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana Impulsa', 'phone' => '3001234567', 'data_consent' => true])
        ->assertCreated()
        ->assertJsonPath('name', 'Ana Impulsa')
        ->json('code');

    expect($code)->toMatch('/^IMP[0-9]+$/')
        ->and(DB::table('promoters')->where('code', $code)->exists())->toBeTrue();

    $otro = $this->postJson('/v1/admin/impulsadores', ['name' => 'Beto', 'data_consent' => true])->assertCreated()->json('code');
    expect($otro)->toBe('IMP'.((int) substr($code, 3) + 1));
});

it('el listado trae cada impulsador con sus descargas y su comisión', function () {
    comoTecnologia();
    Ajustes::guardar(['operacion.comision_impulsador' => 2500], null);

    $code = $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana', 'data_consent' => true])->json('code');
    $comprador = Personas::con(1);
    Promoter::atribuir($code, $comprador->getKey());
    // Repetida, no se paga dos veces.
    Promoter::atribuir($code, $comprador->getKey());
    Promoter::atribuir($code, Personas::con(1)->getKey());

    $this->getJson('/v1/admin/impulsadores')->assertOk()
        ->assertJsonPath('comision_por_descarga', 2500)
        ->assertJsonPath('impulsadores.0.code', $code)
        ->assertJsonPath('impulsadores.0.downloads', 2)
        ->assertJsonPath('impulsadores.0.commission', 5000);
});

it('un código inválido no atribuye nada', function () {
    $comprador = Personas::con(1);
    Promoter::atribuir('IMP-NOEXISTE', $comprador->getKey());

    expect(DB::table('promoter_downloads')->count())->toBe(0);
});

it('se editan sus datos y al apagarlo su código deja de atribuir', function () {
    comoTecnologia();
    $r = $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana', 'data_consent' => true])->assertCreated();
    $id = $r->json('id');
    $code = $r->json('code');

    $this->putJson("/v1/admin/impulsadores/{$id}", ['name' => 'Ana María', 'phone' => '3009998877'])
        ->assertOk()->assertJsonPath('name', 'Ana María')->assertJsonPath('code', $code)->assertJsonPath('status', 1);

    $this->putJson("/v1/admin/impulsadores/{$id}", ['status' => false])->assertOk()->assertJsonPath('status', 0);
    Promoter::atribuir($code, Personas::con(1)->getKey());
    expect(DB::table('promoter_downloads')->count())->toBe(0);

    $this->putJson("/v1/admin/impulsadores/{$id}", ['status' => true])->assertOk()->assertJsonPath('status', 1);
    Promoter::atribuir($code, Personas::con(1)->getKey());
    expect(DB::table('promoter_downloads')->count())->toBe(1);
});

it('editar un impulsador exige gestionar marketing y valida el correo', function () {
    comoTecnologia();
    $id = $this->postJson('/v1/admin/impulsadores', ['name' => 'Beto', 'data_consent' => true])->json('id');

    $this->putJson("/v1/admin/impulsadores/{$id}", ['email' => 'no-es-correo'])->assertStatus(422)->assertJsonValidationErrors(['email']);
    $this->putJson('/v1/admin/impulsadores/999999', ['name' => 'X'])->assertNotFound();

    Sanctum::actingAs(Personas::con(1));
    $this->putJson("/v1/admin/impulsadores/{$id}", ['name' => 'X'])->assertForbidden();
});

it('sin la autorización de datos no se registra', function () {
    comoTecnologia();

    $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana'])
        ->assertStatus(422)->assertJsonValidationErrors('data_consent');
});

it('guarda el documento y la cuenta de pago, y dice si están completos', function () {
    comoTecnologia();

    $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana', 'data_consent' => true])
        ->assertCreated()
        ->assertJsonPath('datos_de_pago_completos', false)
        ->assertJsonPath('data_consent_at', fn ($v) => $v !== null);

    $r = $this->postJson('/v1/admin/impulsadores', [
        'name' => 'Beto', 'data_consent' => true,
        'document_type' => 'CC', 'document_number' => '1012345678',
        'payout_method' => 'banco', 'payout_bank' => 'Bancolombia',
        'payout_account_type' => 'ahorros', 'payout_account' => '12345678901',
    ])->assertCreated()->assertJsonPath('datos_de_pago_completos', true);

    // Al pasarlo a Nequi, el banco y el tipo de cuenta viejos se borran.
    $this->putJson('/v1/admin/impulsadores/'.$r->json('id'), ['payout_method' => 'nequi', 'payout_account' => '3001234567'])
        ->assertOk()
        ->assertJsonPath('payout_method', 'nequi')
        ->assertJsonPath('payout_bank', null)
        ->assertJsonPath('payout_account_type', null);

    $this->getJson('/v1/admin/impulsadores')->assertOk()
        ->assertJsonPath('impulsadores.0.document_number', '1012345678');
});

it('no deja dos impulsadores con el mismo documento ni datos de pago a medias', function () {
    comoTecnologia();
    $base = ['data_consent' => true, 'document_type' => 'CC', 'document_number' => '1012345678'];
    $this->postJson('/v1/admin/impulsadores', ['name' => 'Ana'] + $base)->assertCreated();

    $this->postJson('/v1/admin/impulsadores', ['name' => 'Otra'] + $base)
        ->assertStatus(422)->assertJsonValidationErrors('document_number');

    $this->postJson('/v1/admin/impulsadores', ['name' => 'Beto', 'data_consent' => true, 'payout_method' => 'banco', 'payout_account' => '123456'])
        ->assertStatus(422)->assertJsonValidationErrors(['payout_bank', 'payout_account_type']);

    $this->postJson('/v1/admin/impulsadores', ['name' => 'Caro', 'data_consent' => true, 'payout_account' => '30012-34'])
        ->assertStatus(422)->assertJsonValidationErrors(['payout_account', 'payout_method']);
});

it('el código del impulsador se acepta como lo escriba la persona', function () {
    $comprador = Personas::con(1);
    $impulsador = Promoter::create(['name' => 'Ana', 'code' => 'IMP7', 'status' => 1]);

    Promoter::atribuir(' imp-7 ', $comprador->getKey());

    expect($impulsador->downloads()->count())->toBe(1);
});
