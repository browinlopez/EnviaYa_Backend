<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Lee cada pantalla del panel y del inversionista con datos reales: ninguna puede caerse con un 500.
function barrer(User $quien, array $uris): array
{
    Sanctum::actingAs($quien);
    $caidas = [];
    foreach ($uris as $uri) {
        // Cada lectura en su punto de guardado: en PostgreSQL un error aborta la transacción entera.
        DB::connection('pgsql_v3')->beginTransaction();
        $r = test()->getJson('/'.$uri);
        DB::connection('pgsql_v3')->rollBack();
        if ($r->baseResponse->getStatusCode() >= 500) {
            $caidas[] = $uri.' → '.mb_substr((string) ($r->exception?->getMessage() ?? $r->json('message')), 0, 300);
        }
    }

    return $caidas;
}

function lecturasSinParametros(string $prefijo): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), $prefijo) && ! str_contains($r->uri(), '{'))
        ->map(fn ($r) => $r->uri())->values()->all();
}

it('el panel y el inversionista leen todas sus pantallas sobre la V3 sin caerse', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $admin = Personas::con(4);
    $kinds = ['financial', 'commercial', 'operational', 'businesses'];

    $uris = array_merge(
        lecturasSinParametros('v1/admin'),
        array_map(fn ($k) => "v1/admin/reports/{$k}", $kinds),
        array_map(fn ($k) => "v1/admin/reports/{$k}/excel", $kinds),
        ["v1/admin/orders/{$id}", 'v1/admin/domiciliaries/'.Flota::domiId($e->domi), "v1/admin/businesses/{$e->negocio->id}"],
    );

    $caidas = array_merge(barrer($admin, $uris), barrer(Personas::con(7), lecturasSinParametros('v1/inversionista')));

    $otras = fn (array $fuera) => array_values(array_filter(lecturasSinParametros('v1/'),
        fn ($u) => ! str_starts_with($u, 'v1/admin') && ! str_starts_with($u, 'v1/inversionista')
            && ! collect($fuera)->contains(fn ($f) => str_starts_with($u, $f))));
    $caidas = array_merge($caidas, barrer($e->dueno, $otras(['v1/conjunto', 'v1/domiciliar', 'v1/pse'])),
        barrer($e->vecino, $otras(['v1/negocio', 'v1/conjunto', 'v1/domiciliar', 'v1/pse'])),
        barrer($e->domi, $otras(['v1/negocio', 'v1/conjunto', 'v1/pse'])));

    expect($caidas)->toBe([]);
});
