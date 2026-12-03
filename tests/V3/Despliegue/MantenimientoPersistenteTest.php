<?php

use Illuminate\Foundation\MaintenanceModeManager;

beforeEach(function () {
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    $this->app->forgetInstance(MaintenanceModeManager::class);
});

afterEach(fn () => $this->artisan('up'));

it('el modo mantenimiento vive en storage/app, el volumen que sobrevive al redespliegue', function () {
    expect(config('cache.stores.mantenimiento'))
        ->toBe(['driver' => 'file', 'path' => storage_path('app/mantenimiento')]);
});

it('en mantenimiento la API responde 503 y /up sigue sano: el contenedor nuevo arranca', function () {
    $this->artisan('down')->assertSuccessful();

    expect($this->app->maintenanceMode()->active())->toBeTrue();
    $this->get('/up')->assertOk();
    $this->getJson('/v1/product/schema?business_id=1')->assertStatus(503);
});
