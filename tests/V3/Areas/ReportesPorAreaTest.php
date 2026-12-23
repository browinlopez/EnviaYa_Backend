<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureReportAccess;
use App\Http\Requests\Admin\InformeDelPanelRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

dataset('reportes de cada área', [
    'tecnología' => ['sistema', ['financial', 'commercial', 'operational', 'businesses', 'complexes']],
    'gerencia' => ['gerencia', ['financial', 'operational', 'businesses', 'complexes']],
    'gerencia comercial' => ['comercial', ['commercial']],
    'contabilidad' => ['contabilidad', ['financial', 'businesses']],
    'sst' => ['sst', ['operational']],
    'calidad' => ['calidad', ['operational']],
    'marketing' => ['marketing', []],
    'asesores' => ['asesores_comerciales', []],
    'impulsadores' => ['impulsadores', []],
]);

it('cada área abre solo sus reportes, por cualquier puerta', function (string $area, array $suyos) {
    Mail::fake();
    // Son muchas peticiones seguidas: el tope por minuto no es lo que se mide aquí.
    $this->withoutMiddleware(ThrottleRequests::class);
    Sanctum::actingAs($u = Personas::con(4, ['area' => $area]));

    foreach (['financial', 'commercial', 'operational', 'businesses', 'complexes'] as $tipo) {
        $espera = in_array($tipo, $suyos, true) ? 200 : 403;
        $this->getJson("/v1/admin/reports/{$tipo}")->assertStatus($espera);
        $this->getJson("/v1/admin/reports-informe?formato=xlsx&seccion={$tipo}")->assertStatus($espera);
        $this->postJson('/v1/admin/reports-informe/enviar', ['formato' => 'xlsx', 'seccion' => $tipo, 'para' => ['a@prueba.com']])->assertStatus($espera);
        if (in_array($tipo, ['financial', 'commercial', 'operational'], true)) {
            $this->get("/v1/admin/reports/{$tipo}/excel")->assertStatus($espera);
        }
    }

    $this->getJson('/v1/admin/reports-informe?formato=xlsx')->assertStatus($suyos === [] ? 403 : 200);
    $this->getJson('/v1/admin/reports-desglose')->assertStatus(in_array('financial', $suyos, true) ? 200 : 403);
    $this->getJson('/v1/admin/reports-cohortes')->assertStatus(in_array('commercial', $suyos, true) ? 200 : 403);
    $this->getJson('/v1/admin/reports-metas')->assertStatus(array_diff(['financial', 'operational'], $suyos) === [] ? 200 : 403);

    // «Todo» no cuela lo ajeno: el informe completo es el de su área.
    expect(EnsureReportAccess::reportesDe($u))->toBe($suyos);
})->with('reportes de cada área');

it('el informe completo trae solo las secciones del área', function () {
    Sanctum::actingAs($u = Personas::con(4, ['area' => 'contabilidad']));

    $r = InformeDelPanelRequest::create('/', 'GET', ['formato' => 'pdf']);
    $r->setContainer(app())->setUserResolver(fn () => $u);
    $r->validateResolved();

    expect($r->secciones())->toBe(['financial', 'businesses']);
});
