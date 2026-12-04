<?php

declare(strict_types=1);

use App\Models\Marketing\PushCampaign;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('un comprador con sesión web no alcanza el panel viejo: las rutas ya no existen', function (string $ruta) {
    $this->actingAs(Personas::con(1));

    $this->get($ruta)->assertNotFound();
})->with([
    '/admin/negocios', '/admin/domiciliarios', '/admin/compradores', '/admin/conjuntos', '/admin/productos',
    '/admin/owners', '/admin/category-business', '/admin/reportes/financieros', '/admin/reportes/financieros/export',
]);

it('escribir en el panel viejo tampoco: no hay dónde', function () {
    $this->actingAs(Personas::con(1));

    $this->delete('/admin/negocios/1')->assertNotFound();
    $this->put('/admin/domiciliarios/1')->assertNotFound();
    $this->post('/admin/productos/store')->assertNotFound();
});

it('los libros de Excel del panel nuevo piden permiso', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/reports/financial/excel')->assertForbidden();
});

it('quien llega al dashboard viejo acaba en el panel', function () {
    config(['app.panel_url' => 'https://panel.ejemplo.test']);
    $this->actingAs(Personas::con(1));

    $this->get('/dashboard')->assertRedirect('https://panel.ejemplo.test');
});

dataset('listados con filtro de estado', [
    'campañas de pauta' => ['/v1/admin/marketing/campaigns', [0, 1, 2, 3], 99],
    'incidentes de SST' => ['/v1/admin/sst/incidentes', [0, 1, 2], 99],
    'liquidaciones' => ['/v1/admin/settlements', [0, 1, 2, 3], 99],
    'PQRS' => ['/v1/admin/pqrs', [0, 1, 2, 3], 99],
    'solicitudes de la web' => ['/v1/admin/solicitudes', [0, 1, 2, 3], 99],
    'depósitos de efectivo' => ['/v1/admin/cash-deposits', ['pendiente', 'confirmada', 'rechazada'], 'inventado'],
]);

it('el filtro de estado acepta los que existen y rechaza con 422 el que no', function (string $ruta, array $validos, $invalido) {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson($ruta)->assertSuccessful();
    foreach ($validos as $estado) {
        $this->getJson($ruta.'?state='.$estado)->assertSuccessful();
    }
    $this->getJson($ruta.'?state='.$invalido)->assertStatus(422)->assertJsonValidationErrors('state');
})->with('listados con filtro de estado');

it('una campaña de avisos no se marca enviada a mano', function () {
    expect(PushCampaign::ESTADOS_A_MANO)->not->toContain(PushCampaign::ENVIADA);
});
