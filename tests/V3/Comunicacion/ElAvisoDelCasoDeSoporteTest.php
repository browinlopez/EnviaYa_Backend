<?php

declare(strict_types=1);

use App\Jobs\AvisarDeCasoDeSoporte;
use App\Mail\CasoDeSoporte;
use App\Models\Operacion\Pqrs;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

$caso = ['type' => 'reclamo', 'subject' => 'Me cobraron dos veces', 'description' => 'El pedido salió doble en la tarjeta.'];

it('un caso desde la app despacha el aviso al equipo, en la cola', function () use ($caso) {
    Queue::fake();
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co']]);
    Sanctum::actingAs(Personas::con(1));

    $this->postJson('/v1/ayuda', $caso)->assertCreated();

    Queue::assertPushed(AvisarDeCasoDeSoporte::class);
    Mail::assertNothingSent();
});

it('el correo dice radicado, tipo, prioridad, quién y qué pasó', function () use ($caso) {
    Mail::fake();
    config(['alertas.correo' => ['gerencia@ejemplo.co'], 'app.panel_url' => 'https://panel.ejemplo.test']);
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);

    $codigo = $this->postJson('/v1/ayuda', $caso)->assertCreated()->json('code');
    $pqrs = Pqrs::where('code', $codigo)->firstOrFail();

    (new AvisarDeCasoDeSoporte((int) $pqrs->getKey()))->handle();

    Mail::assertSent(CasoDeSoporte::class, function (CasoDeSoporte $correo) use ($codigo, $vecino) {
        $cuerpo = $correo->render();

        return $correo->hasTo('gerencia@ejemplo.co')
            && str_contains($correo->envelope()->subject, "Reclamo {$codigo} (prioridad alta)")
            && str_contains($cuerpo, (string) $vecino->email)
            && str_contains($cuerpo, 'El pedido salió doble')
            && str_contains($cuerpo, 'https://panel.ejemplo.test/pqrs');
    });
});

it('sin ALERTAS_CORREO no se manda nada y el trabajo no se cae', function () use ($caso) {
    Mail::fake();
    config(['alertas.correo' => []]);
    Sanctum::actingAs(Personas::con(1));

    $codigo = $this->postJson('/v1/ayuda', $caso)->assertCreated()->json('code');

    (new AvisarDeCasoDeSoporte((int) Pqrs::where('code', $codigo)->value('id')))->handle();

    Mail::assertNothingSent();
});
