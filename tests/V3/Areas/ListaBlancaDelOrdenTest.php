<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

dataset('listados del panel', [
    'pagos' => '/v1/admin/payments',
    'pedidos' => '/v1/admin/orders',
    'usuarios' => '/v1/admin/users',
    'negocios' => '/v1/admin/businesses',
    'reseñas' => '/v1/admin/reviews?scope=business',
    'comprobantes' => '/v1/admin/invoices',
    'liquidaciones' => '/v1/admin/settlements',
]);

it('una columna de orden fuera de la lista blanca no llega al SQL', function (string $ruta) {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e), $e->domi);
    Sanctum::actingAs(Personas::con(4));
    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = strtolower($q->sql);
    });
    $separador = str_contains($ruta, '?') ? '&' : '?';

    foreach (['(SELECT 1)', 'DROP TABLE users', 'id; delete from sales'] as $sort) {
        $this->getJson($ruta.$separador.'page=1&per_page=5&dir=asc&sort='.urlencode($sort))->assertOk();
    }

    expect(collect($sql)->filter(fn ($s) => str_contains($s, '(select 1)') || str_contains($s, 'drop table')
        || str_contains($s, 'delete from sales'))->all())->toBe([]);
})->with('listados del panel');

it('el tamaño de página tiene techo duro', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/orders?page=1&per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 200);
    $this->getJson('/v1/admin/payments?page=1&per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 200);
});

it('el promedio de reseñas queda indefinido cuando no hay ninguna', function () {
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/reviews?scope=business&page=1&per_page=5')->assertOk();

    expect($r->json('summary.promedio'))->toBeNull();
});
