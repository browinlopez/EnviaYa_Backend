<?php

declare(strict_types=1);

// El Inicio junta sus conteos en pocas idas a la base y cada cifra sigue valiendo lo mismo.

use App\Models\Area;
use App\Models\Marketing\Banner;
use App\Models\Operacion\DomiciliaryDocument;
use App\Models\Operacion\SafetyIncident;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use App\Queries\PedidosDelPanel;
use App\Support\FiltroDeFechas;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

/** Las consultas que corre una petición, sin las del montaje de la prueba. */
function consultasDe(callable $peticion): array
{
    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = $q->sql;
    });
    $peticion();

    return $sql;
}

it('cada conteo del Inicio da lo mismo que contarlo por separado', function () {
    // Algo que contar en cada bloque: una tienda sin ubicación ni tipo y una PQRS sin asignar.
    Tiendas::crear(['name' => 'Sin mapa V3', 'latitude' => null, 'longitude' => null, 'type' => null]);
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/pqrs', [
        'type' => 'peticion', 'channel' => 'llamada', 'priority' => 'baja', 'subject' => 'Sin dueño', 'description' => 'x',
    ])->assertCreated();

    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();
    $t = $r->json('totals');
    $b = $r->json('blocks');

    $hoy = Carbon::today()->toDateString();
    $activos = PedidosComoAntes::tabla()->whereIn('o.state', OrdersSales::ACTIVOS);
    $abiertas = DB::table('support_requests')->whereIn('status', [0, 1]);
    $desde30 = Carbon::now()->subDays(30);

    expect($t['users'])->toBe(DB::table('users')->count())
        ->and($t['businesses'])->toBe(DB::table('businesses')->count())
        ->and($t['products'])->toBe(DB::table('products')->count())
        ->and($t['active_orders'])->toBe((clone $activos)->count())
        ->and($t['stalled_orders'])->toBe((clone $activos)->where('o.sale_date', '<', Carbon::now()->subDay())->count())
        ->and($t['pending_payment'])->toBe((clone $activos)
        ->whereNotExists(fn ($q) => (new PedidosDelPanel)->pagoAprobado($q))->count())
        ->and($b['contabilidad']['unpaid_orders'])->toBe($t['pending_payment']);

    $sst = $b['sst'];
    $obligatorios = DomiciliaryDocument::enV3(DomiciliaryDocument::OBLIGATORIOS);
    $completos = DB::table('courier_documents')->where('status', 1)->whereIn('type', $obligatorios)
        ->tap(fn ($q) => FiltroDeFechas::desde($q, 'expiration_date', $hoy))
        ->groupBy('courier_id')->havingRaw('COUNT(DISTINCT type) = ?', [count($obligatorios)])
        ->pluck('courier_id')->count();
    expect($sst['couriers_active'])->toBe(DB::table('couriers')->where('status', 1)->count())
        ->and($sst['couriers_incomplete'])->toBe(max(0, $sst['couriers_active'] - $completos))
        ->and($sst['expired'])->toBe(DB::table('courier_documents')->where('status', 1)
        ->tap(fn ($q) => FiltroDeFechas::antesDe($q, 'expiration_date', $hoy))->count())
        ->and($sst['incidents_serious'])->toBe(DB::table('safety_incidents')->whereIn('status', [0, 1])
        ->where('severity', SafetyIncident::GRAVEDADES_V3['grave'])->count())
        ->and($sst['days_off'])->toBe((int) DB::table('safety_incidents')
        ->where('occurred_at', '>=', Carbon::now()->subDays(90))->sum('days_off'));

    $calidad = $b['calidad'];
    expect($calidad['pqrs_open'])->toBe((clone $abiertas)->count())
        ->and($calidad['pqrs_unassigned'])->toBe((clone $abiertas)->whereNull('assigned_to')->count())
        ->and($calidad['pqrs_unassigned'])->toBeGreaterThanOrEqual(1)
        ->and($calidad['negative_reviews_30d'])->toBe(
            DB::table('business_reviews')->where('created_at', '>=', $desde30)->where('qualification', '<=', 2)->count()
            + DB::table('courier_reviews')->where('created_at', '>=', $desde30)->where('qualification', '<=', 2)->count()
        );

    expect($b['marketing']['banners_live'])->toBe(Banner::entregable()->count())
        ->and($b['marketing']['impressions_30d'])->toBeInt();

    $comercial = $b['comercial'];
    expect($comercial['businesses_total'])->toBe($t['businesses'])
        ->and($comercial['businesses_hidden'])->toBe(DB::table('businesses')->where('is_active', false)->count())
        ->and($comercial['without_type'])->toBe(DB::table('businesses')->whereNull('business_category_id')->count())
        ->and($comercial['without_type'])->toBeGreaterThanOrEqual(1)
        ->and($comercial['products_no_image'])->toBe(DB::table('products')
        ->where(fn ($q) => $q->whereNull('image')->orWhere('image', ''))->count())
        ->and($comercial['residents_pending'])->toBe((int) DB::table('v_complex_active_residents')
        ->where('confirmation_status', 'pending')->selectRaw('COUNT(DISTINCT user_id) as total')->value('total'));
});

it('el Inicio no vuelve a pedir cada conteo por separado', function () {
    Sanctum::actingAs(Personas::con(4));

    $sql = consultasDe(fn () => $this->getJson('/v1/admin/overview?range=7')->assertOk());

    // Eran más de cincuenta; el techo deja margen para una cifra nueva, no para volver al goteo.
    expect(count($sql))->toBeLessThanOrEqual(30);
});

it('los permisos del área se leen una vez por petición', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia']));
    expect(Area::where('code', 'gerencia')->value('is_system'))->toBeFalse();

    $sql = consultasDe(fn () => $this->getJson('/v1/admin/overview?range=7')->assertOk());

    expect(collect($sql)->filter(fn ($s) => str_contains($s, '"area_modules"'))->count())->toBe(1);
});
