<?php

declare(strict_types=1);

// El informe con la marca sale de los mismos reportes de la pantalla; cada reporte trae su lectura.

use App\Mail\InformeDelPanelMail;
use App\Services\Reportes\LecturaDelReporte;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('cada reporte trae «lo que dicen las cifras»', function () {
    Sanctum::actingAs(Personas::con(4));

    foreach (['financial', 'commercial', 'operational', 'businesses', 'complexes'] as $tipo) {
        $r = $this->getJson("/v1/admin/reports/{$tipo}?range=30")->assertOk();
        expect($r->json('lectura'))->toBeArray();
        foreach ($r->json('lectura') as $frase) {
            expect($frase['tono'])->toBeIn(['bien', 'mal', 'ojo', 'info'])
                ->and($frase['texto'])->toBeString()->not->toBeEmpty();
        }
    }
});

it('descarga el informe completo en PDF y una pestaña en Excel', function () {
    Sanctum::actingAs(Personas::con(4));

    $pdf = $this->get('/v1/admin/reports-informe?formato=pdf&range=30')->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf')
        ->and((string) $pdf->headers->get('content-disposition'))->toContain('informe-de-la-operacion')
        ->and(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF');

    $xlsx = $this->get('/v1/admin/reports-informe?formato=xlsx&seccion=financial&range=7')->assertOk();
    expect((string) $xlsx->headers->get('content-disposition'))->toContain('reporte-financiero')->toContain('.xlsx');
});

it('rechaza un formato o una pestaña que no existen', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/reports-informe?formato=doc')->assertUnprocessable();
    $this->getJson('/v1/admin/reports-informe?formato=pdf&seccion=inventada')->assertUnprocessable();
});

it('un cliente de la app no descarga el informe', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/reports-informe?formato=pdf')->assertForbidden();
});

it('la lectura dice si subió o bajó y no inventa cambios sin base', function () {
    $frases = LecturaDelReporte::de('financial', [
        'totals' => ['orders' => 10, 'revenue' => 200000, 'avg_ticket' => 20000, 'subtotal' => 150000, 'discounts' => 30000],
        'previous' => ['orders' => 5, 'revenue' => 100000, 'avg_ticket' => 20000],
        'pos' => ['revenue' => 0],
    ]);
    $textos = array_column($frases, 'texto');

    expect($textos)->toContain('El ingreso por pedidos de la app subió 100,0 % frente al periodo anterior.')
        ->and(implode(' ', $textos))->toContain('descuentos')
        ->and(LecturaDelReporte::variacion(5, 0))->toBeNull();
});

it('envía el informe por correo con el archivo adjunto', function () {
    Mail::fake();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/admin/reports-informe/enviar', [
        'formato' => 'pdf', 'seccion' => 'financial', 'range' => 30,
        'para' => ['Socio@Ejemplo.com', 'socio@ejemplo.com', 'otra@ejemplo.com'], 'nota' => 'Para la junta del lunes',
    ])->assertOk()->assertJsonPath('sent_to', ['socio@ejemplo.com', 'otra@ejemplo.com']);

    Mail::assertSent(InformeDelPanelMail::class, function (InformeDelPanelMail $m) {
        return $m->hasTo('socio@ejemplo.com')
            && str_ends_with($m->nombreArchivo, '.pdf')
            && str_starts_with($m->archivo, '%PDF')
            && $m->nota === 'Para la junta del lunes'
            && str_contains($m->render(), 'te envía este informe');
    });
});

it('no envía sin destinatarios válidos ni a más de cinco', function () {
    Mail::fake();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/admin/reports-informe/enviar', ['formato' => 'xlsx'])->assertUnprocessable();
    $this->postJson('/v1/admin/reports-informe/enviar', ['formato' => 'xlsx', 'para' => ['no-es-correo']])->assertUnprocessable();
    $this->postJson('/v1/admin/reports-informe/enviar', [
        'formato' => 'xlsx', 'para' => array_map(fn ($i) => "p{$i}@ejemplo.com", range(1, 6)),
    ])->assertUnprocessable();

    Mail::assertNothingSent();
});
