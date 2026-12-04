<?php

declare(strict_types=1);

use App\Models\Operacion\LandingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

/** @param array<string, mixed> $extra */
function pqrsWeb(array $extra = []): array
{
    return $extra + [
        'nombre' => 'Luz Ortega', 'contacto' => 'luz@ejemplo.co', 'clase' => 'Reclamo', 'motivo' => 'PQRS: Reclamo',
        'tipo' => 'pqrs', 'pedido' => '4621', 'mensaje' => 'Llegó el arroz roto.', 'consentimiento' => '1',
    ];
}

function solicitudesCon(string $contacto): int
{
    return LandingRequest::where('contact', $contacto)->count();
}

beforeEach(fn () => Storage::fake(LandingRequest::ADJUNTO_DISCO));

it('sin autorización de tratamiento de datos no se guarda nada', function () {
    $this->postJson('/v1/solicitudes-free', ['nombre' => 'Quien sea', 'contacto' => 'quien@sea.co', 'consentimiento' => false])
        ->assertStatus(422)->assertJsonValidationErrors('consentimiento');

    expect(solicitudesCon('quien@sea.co'))->toBe(0);
});

it('lo que cae en la trampa responde que sí y no se guarda', function () {
    $this->postJson('/v1/solicitudes-free', ['contacto' => 'bot@ejemplo.co', 'consentimiento' => true, 'empresa' => 'Relleno'])
        ->assertCreated();

    expect(solicitudesCon('bot@ejemplo.co'))->toBe(0);
});

it('la foto de la PQRS va al disco privado con nombre al azar, y el panel no ve la ruta', function () {
    $this->post('/v1/solicitudes-free', pqrsWeb(['adjunto' => UploadedFile::fake()->image('Luz Ortega recibo.jpg')]),
        ['Accept' => 'application/json'])->assertCreated();

    $s = LandingRequest::where('contact', 'luz@ejemplo.co')->latest('id')->firstOrFail();
    expect($s->attachment_path)->toStartWith('solicitudes/'.$s->code.'/')->not->toContain('Ortega')
        ->and($s->attachment_name)->toBe('Luz Ortega recibo.jpg')
        ->and($s->toArray())->not->toHaveKey('attachment_path')
        ->and($s->toArray()['tiene_adjunto'])->toBeTrue();
    Storage::disk(LandingRequest::ADJUNTO_DISCO)->assertExists($s->attachment_path);
});

it('un adjunto que no es foto ni PDF se rechaza, y en otro formulario no se guarda', function () {
    $this->post('/v1/solicitudes-free', pqrsWeb(['adjunto' => UploadedFile::fake()->create('programa.exe', 10, 'application/octet-stream')]),
        ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('adjunto');

    $this->post('/v1/solicitudes-free', [
        'contacto' => 'vecino@ejemplo.co', 'tipo' => 'vecino', 'consentimiento' => '1', 'adjunto' => UploadedFile::fake()->image('foto.jpg'),
    ], ['Accept' => 'application/json'])->assertCreated();

    expect(LandingRequest::where('contact', 'vecino@ejemplo.co')->value('attachment_path'))->toBeNull()
        ->and(Storage::disk(LandingRequest::ADJUNTO_DISCO)->allFiles())->toBeEmpty();
});

it('el panel descarga el adjunto con permiso de área; SST no, y sin adjunto es 404', function () {
    $this->post('/v1/solicitudes-free', pqrsWeb(['adjunto' => UploadedFile::fake()->image('recibo.jpg')]),
        ['Accept' => 'application/json'])->assertCreated();
    $this->postJson('/v1/solicitudes-free', ['contacto' => 'sin@adjunto.co', 'tipo' => 'vecino', 'consentimiento' => true])->assertCreated();
    $con = LandingRequest::where('contact', 'luz@ejemplo.co')->latest('id')->value('id');
    $sin = LandingRequest::where('contact', 'sin@adjunto.co')->value('id');

    Sanctum::actingAs(Personas::con(4, ['area' => 'sst']));
    $this->get("/v1/admin/solicitudes/{$con}/adjunto")->assertForbidden();

    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));
    $this->get("/v1/admin/solicitudes/{$con}/adjunto")->assertOk()->assertDownload('recibo.jpg');
    $this->getJson("/v1/admin/solicitudes/{$sin}/adjunto")->assertNotFound();
});
