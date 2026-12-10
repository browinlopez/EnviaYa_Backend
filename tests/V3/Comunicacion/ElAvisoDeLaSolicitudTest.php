<?php

declare(strict_types=1);

use App\Jobs\AvisarDeSolicitudDeLaWeb;
use App\Mail\SolicitudDeLaWeb;
use App\Models\Operacion\LandingRequest;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * El formulario de la web avisaba a NADIE.
 *
 * Guardaba la solicitud con su radicado y ahí se quedaba. La bandeja del panel
 * existe, pero sólo funciona si alguien se acuerda de abrirla, y dos de estos
 * tipos tienen plazo prometido por escrito en la web —eliminación de cuenta y
 * PQRS, quince días hábiles— donde enterarse tarde es incumplir una promesa
 * pública.
 *
 * Estas pruebas fijan las tres cosas que importan: que se despacha, que va en
 * la COLA y no en la petición, y que sin `ALERTAS_CORREO` no se cae nada.
 */

/** @param array<string, mixed> $extra */
function comercioWeb(array $extra = []): array
{
    return $extra + [
        'nombre' => 'Marta Pérez',
        'contacto' => 'marta@ejemplo.co',
        'barrio' => 'Alameda del Río',
        'tipo' => 'comercio',
        'mensaje' => 'Tengo una tienda en la esquina y quiero vender por la app.',
        'consentimiento' => '1',
    ];
}

it('una solicitud de la web despacha el aviso al equipo', function () {
    Queue::fake();

    $this->postJson('/v1/solicitudes-free', comercioWeb())->assertCreated();

    $id = (int) LandingRequest::where('contact', 'marta@ejemplo.co')->value('id');

    Queue::assertPushed(AvisarDeSolicitudDeLaWeb::class);
    expect($id)->toBeGreaterThan(0);
});

it('va en la cola y NO en la petición: el correo no se manda al contestar', function () {
    Queue::fake();
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co']]);

    $this->postJson('/v1/solicitudes-free', comercioWeb(['contacto' => 'otra@ejemplo.co']))
        ->assertCreated();

    // Quien manda el formulario está esperando su radicado: el SMTP no es suyo.
    Mail::assertNothingSent();
});

it('el correo nombra el radicado, el tipo y a quién hay que llamar', function () {
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co']]);

    $this->postJson('/v1/solicitudes-free', comercioWeb(['contacto' => 'tercera@ejemplo.co']))
        ->assertCreated();

    $solicitud = LandingRequest::where('contact', 'tercera@ejemplo.co')->firstOrFail();

    (new AvisarDeSolicitudDeLaWeb((int) $solicitud->getKey()))->handle();

    Mail::assertSent(SolicitudDeLaWeb::class, function (SolicitudDeLaWeb $correo) use ($solicitud) {
        $cuerpo = $correo->render();

        return $correo->hasTo('gerencia@ejemplo.co')
            && str_contains($cuerpo, $solicitud->code)
            && str_contains($cuerpo, 'quiere poner su comercio')
            && str_contains($cuerpo, 'tercera@ejemplo.co')
            && str_contains($cuerpo, 'Marta Pérez');
    });
});

it('una PQRS dice en el asunto que tiene plazo, y el plazo va en el cuerpo', function () {
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co']]);

    $this->postJson('/v1/solicitudes-free', [
        'nombre' => 'Luz Ortega', 'contacto' => 'luz@ejemplo.co', 'tipo' => 'pqrs',
        'mensaje' => 'Llegó el arroz roto.', 'consentimiento' => '1',
    ])->assertCreated();

    $solicitud = LandingRequest::where('contact', 'luz@ejemplo.co')->firstOrFail();
    expect($solicitud->due_at)->not->toBeNull();

    (new AvisarDeSolicitudDeLaWeb((int) $solicitud->getKey()))->handle();

    Mail::assertSent(SolicitudDeLaWeb::class, fn (SolicitudDeLaWeb $correo) => str_contains(
        $correo->envelope()->subject, 'CON PLAZO',
    ) && str_contains($correo->render(), $solicitud->due_at->format('d/m/Y')));
});

it('sin ALERTAS_CORREO no se manda nada y el trabajo no se cae', function () {
    Mail::fake();
    config(['alertas.correo' => []]);

    $this->postJson('/v1/solicitudes-free', comercioWeb(['contacto' => 'cuarta@ejemplo.co']))
        ->assertCreated();

    $solicitud = LandingRequest::where('contact', 'cuarta@ejemplo.co')->firstOrFail();

    (new AvisarDeSolicitudDeLaWeb((int) $solicitud->getKey()))->handle();

    Mail::assertNothingSent();
});

it('si la solicitud ya no existe, el trabajo no lanza', function () {
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co']]);

    (new AvisarDeSolicitudDeLaWeb(999999))->handle();

    Mail::assertNothingSent();
});

it('lo que cae en la trampa antispam no avisa a nadie', function () {
    Queue::fake();

    $this->postJson('/v1/solicitudes-free', comercioWeb([
        'contacto' => 'bot@ejemplo.co',
        'empresa' => 'Relleno',
    ]))->assertCreated();

    Queue::assertNothingPushed();
});
