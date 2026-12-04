<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

beforeEach(function () {
    config([
        'filesystems.disks.r2.key' => 'prueba', 'filesystems.disks.r2.secret' => 'prueba',
        'filesystems.disks.r2.endpoint' => 'https://r2.prueba', 'filesystems.disks.r2.url' => 'https://archivos.prueba',
    ]);
    Storage::fake('r2');
});

function firmaPng(): string
{
    return 'data:image/png;base64,'
        .'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
}

function domiSinFirmar(?string $documento = '1143112233'): User
{
    $domi = Personas::con(3);
    DB::table('couriers')->where('user_id', $domi->getKey())
        ->update(['contract_signed_at' => null, 'contract_media_id' => null, 'document' => $documento]);
    Sanctum::actingAs($domi);

    return $domi;
}

function fichaDe(User $domi): object
{
    return DB::table('couriers')->where('user_id', $domi->getKey())->first();
}

it('lee su acuerdo antes de firmarlo, y sin firmar no hay qué descargar', function () {
    domiSinFirmar();

    $r = $this->getJson('/v1/domiciliaries/contrato')->assertSuccessful();

    expect($r->json('firmado'))->toBeFalse()->and($r->json('url'))->toBeNull()
        ->and(collect($r->json('texto'))->flatten()->implode(' '))->toContain('GEOLOCALIZACIÓN');
});

it('firmarlo lo deja guardado con fecha y ciudad, y no se refirma', function () {
    $domi = domiSinFirmar();
    $cuerpo = ['signature' => firmaPng(), 'city' => 'Barranquilla', 'acepta' => true];

    $this->postJson('/v1/domiciliaries/contrato', $cuerpo)->assertCreated();
    $this->postJson('/v1/domiciliaries/contrato', $cuerpo)->assertStatus(409)->assertJsonPath('reason', 'ya_firmado');

    $ficha = fichaDe($domi);
    expect($ficha->contract_signed_at)->not->toBeNull()->and($ficha->contract_city)->toBe('Barranquilla')
        ->and($ficha->contract_media_id)->not->toBeNull();
    $this->getJson('/v1/domiciliaries/contrato')->assertSuccessful()->assertJsonPath('firmado', true);
});

it('sin aceptar, con una firma que no es imagen o sin documento, no se firma', function () {
    $domi = domiSinFirmar(null);

    $this->postJson('/v1/domiciliaries/contrato', ['signature' => firmaPng(), 'city' => 'Barranquilla'])->assertStatus(422);
    $this->postJson('/v1/domiciliaries/contrato', ['signature' => 'no-es-imagen', 'city' => 'Barranquilla', 'acepta' => true])
        ->assertStatus(422);
    $this->postJson('/v1/domiciliaries/contrato', ['signature' => firmaPng(), 'city' => 'Barranquilla', 'acepta' => true])
        ->assertStatus(422)->assertJsonPath('reason', 'falta_documento');

    expect(fichaDe($domi)->contract_signed_at)->toBeNull();
});

it('el documento se puede escribir en el mismo paso', function () {
    $domi = domiSinFirmar(null);

    $this->postJson('/v1/domiciliaries/contrato', [
        'signature' => firmaPng(), 'city' => 'Barranquilla', 'acepta' => true, 'document' => '1143998877',
    ])->assertCreated();

    expect(fichaDe($domi)->document)->toBe('1143998877');
});

it('quien no es domiciliario no tiene acuerdo, y nadie firma el de otro', function () {
    $otro = domiSinFirmar();
    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/domiciliaries/contrato')->assertForbidden();
    $this->postJson('/v1/domiciliaries/contrato', ['signature' => firmaPng(), 'city' => 'X', 'acepta' => true])->assertForbidden();

    $yo = domiSinFirmar('1140001111');
    $this->postJson('/v1/domiciliaries/contrato', ['signature' => firmaPng(), 'city' => 'X', 'acepta' => true])->assertCreated();

    expect(fichaDe($yo)->contract_signed_at)->not->toBeNull()->and(fichaDe($otro)->contract_signed_at)->toBeNull();
});

it('el acuerdo dice cuánto se guarda la ubicación y que la suspensión tiene causa y plazo', function () {
    domiSinFirmar();

    $texto = collect($this->getJson('/v1/domiciliaries/contrato')->json('texto'))->flatten()->implode(' ');

    expect($texto)->toContain('noventa (90) días calendario')->toContain('la causa concreta')
        ->toContain('diez (10) días hábiles');
});
