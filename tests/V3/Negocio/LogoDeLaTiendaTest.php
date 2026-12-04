<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;

// El PDF rechazado ya lo cubre Contrato/EntradaDelPanelYPedidosTest; aquí, que el bueno se guarde.
it('la tienda sube su logo, queda en su ficha y el de la vecina no se toca', function () {
    config([
        'filesystems.disks.r2.key' => 'prueba',
        'filesystems.disks.r2.secret' => 'prueba',
        'filesystems.disks.r2.endpoint' => 'https://r2.prueba',
        'filesystems.disks.r2.url' => 'https://archivos.prueba',
    ]);
    Storage::fake('r2');
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecina = Tiendas::crear(['logo' => 'https://archivos.prueba/vecina.png']);
    Sanctum::actingAs($dueno);

    $url = $this->post('/v1/negocio/me/logo', [
        'logo' => UploadedFile::fake()->image('logo.png', 400, 400),
    ], ['Accept' => 'application/json'])->assertCreated()->json('logo');

    expect($url)->toStartWith('https://archivos.prueba/')
        ->and(DB::table('businesses')->where('id', $negocio->id)->value('logo'))->toBe($url)
        ->and(DB::table('businesses')->where('id', $vecina->id)->value('logo'))->toBe('https://archivos.prueba/vecina.png');

    Storage::disk('r2')->assertExists(ltrim((string) parse_url($url, PHP_URL_PATH), '/'));
});
