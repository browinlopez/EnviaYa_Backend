<?php

declare(strict_types=1);

use App\Http\Resources\Marketing\BannerResource;
use App\Http\Resources\Sst\DocumentoDelDomiciliarioResource;
use App\Models\Marketing\AdCampaign;
use App\Models\Marketing\Advertiser;
use App\Models\Marketing\Banner;
use App\Models\Operacion\DomiciliaryDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;

// El Resource arma la forma con lista blanca: una columna añadida a la tabla no se publica sola.
function bannerConCampanaV3(): Banner
{
    $anunciante = Advertiser::create(['name' => 'Panadería del centro', 'state' => 1]);

    $campana = AdCampaign::create([
        'advertiser_id' => $anunciante->id,
        'name' => 'Pan de la tarde',
        'objective' => 'traffic',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(7),
        'state' => 1,
    ]);

    $banner = Banner::create([
        'campaign_id' => $campana->id,
        'title' => 'Pan caliente a las 4',
        'placement' => 'home_hero',
        'platform' => 'app',
        'link_type' => 'none',
        'priority' => 1,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(7),
        'state' => 1,
    ]);

    return $banner->load('campaign.advertiser');
}

// La app no es dueña de las tablas (sin ALTER): la columna llega como la leería el modelo.
function columnaQueLlegaDeLaBase(string $modelo, string $columna, string $valor): void
{
    $modelo::retrieved(function (Model $m) use ($columna, $valor) {
        $m->setRawAttributes($m->getAttributes() + [$columna => $valor], true);
    });
}

it('una columna nueva en banners NO sale en la respuesta', function () {
    $banner = bannerConCampanaV3();

    columnaQueLlegaDeLaBase(Banner::class, 'nota_interna_del_equipo', 'este cliente paga tarde');

    $forma = (new BannerResource(
        Banner::with('campaign.advertiser')->find($banner->id),
        [],
    ))->toArray(Request::create('/v1/admin/marketing/banners', 'GET'));

    expect($forma)->not->toHaveKey('nota_interna_del_equipo');

    // Control: el modelo SÍ la ve; sin esto la prueba pasaría si la columna no llegara.
    expect(Banner::find($banner->id)->nota_interna_del_equipo)
        ->toBe('este cliente paga tarde');
});

it('una columna nueva en los documentos del domiciliario NO sale en la respuesta', function () {
    $repartidor = Personas::con(3);
    $domi = (int) DB::table('couriers')->where('user_id', $repartidor->getKey())->value('id');

    $doc = DomiciliaryDocument::create([
        'domiciliary_id' => $domi,
        'type' => DomiciliaryDocument::OBLIGATORIOS[0],
        'number' => 'ABC-123',
        'issued_at' => now()->subMonths(2),
        'expires_at' => now()->addMonths(6),
        'state' => 1,
    ]);

    columnaQueLlegaDeLaBase(DomiciliaryDocument::class, 'observacion_privada', 'pendiente de verificar con la ARL');

    $forma = (new DocumentoDelDomiciliarioResource(
        DomiciliaryDocument::find($doc->id),
    ))->toArray(Request::create('/v1/admin/sst/documentos', 'GET'));

    expect($forma)->not->toHaveKey('observacion_privada');

    expect(DomiciliaryDocument::find($doc->id)->observacion_privada)
        ->toBe('pendiente de verificar con la ARL');
});

it('y lo que SI tiene que salir sigue saliendo, que es la otra mitad', function () {
    $banner = bannerConCampanaV3();

    $forma = (new BannerResource(
        Banner::with('campaign.advertiser')->find($banner->id),
        [$banner->id => 'https://medios/ejemplo.png'],
    ))->toArray(Request::create('/v1/admin/marketing/banners', 'GET'));

    $claves = array_keys($forma);
    sort($claves);

    // Una lista blanca corta pasaría las dos de arriba y rompería el panel.
    expect($claves)->toBe([
        'advertiser_name', 'campaign', 'campaign_id', 'campaign_name',
        'clicks_count', 'created_at', 'ctr', 'ends_at', 'id', 'image_url',
        'impressions_count', 'link_type', 'link_value', 'placement',
        'platform', 'priority', 'starts_at', 'state', 'subtitle',
        'target_business_categories', 'target_complexes',
        'target_municipalities', 'target_roles', 'title', 'updated_at',
    ]);

    expect($forma['image_url'])->toBe('https://medios/ejemplo.png');
    expect($forma['campaign_name'])->toBe('Pan de la tarde');
    expect($forma['advertiser_name'])->toBe('Panadería del centro');
    expect($forma['ctr'])->toBe(0);
});
