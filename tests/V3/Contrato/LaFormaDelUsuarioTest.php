<?php

declare(strict_types=1);

use App\Http\Resources\Usuario\UsuarioResource;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Domiciliary;
use App\Models\Owner\Owner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;

// La app sin DDL: la columna nueva llega como la leería el modelo al traer la fila.
function columnaNuevaAlLeer(string $modelo, string $columna, string $valor): void
{
    $modelo::retrieved(function (Model $m) use ($columna, $valor) {
        $m->setRawAttributes($m->getAttributes() + [$columna => $valor], true);
    });
}

/** @return array{0: User, 1: User, 2: User, 3: Business} comprador, dueño, domiciliario y su tienda */
function losTresRolesDelLogin(array $tienda = []): array
{
    [$dueno, $negocio] = Tiendas::conDueno($tienda);
    $repartidor = Personas::con(3);
    DB::table('business_couriers')->insert([
        'business_id' => $negocio->id, 'courier_id' => Flota::domiId($repartidor), 'status' => 1,
    ]);

    return [Personas::con(1), $dueno, $repartidor, $negocio];
}

it('una columna nueva en user NO sale en la respuesta', function () {
    $u = Personas::con(1);

    columnaNuevaAlLeer(User::class, 'nota_interna_de_riesgo', 'cuenta marcada por soporte');

    $forma = (new UsuarioResource(User::find($u->getKey())))
        ->toArray(Request::create('/v1/profile', 'GET'));

    expect($forma)->not->toHaveKey('nota_interna_de_riesgo');

    // Control: el modelo sí la ve; sin esto pasaría aunque la columna no hubiera llegado.
    expect(User::find($u->getKey())->nota_interna_de_riesgo)
        ->toBe('cuenta marcada por soporte');
});

it('las relaciones que carga el login siguen llegando, en los tres roles', function () {
    // Sin tiendas vinculadas: el filtro de las tiendas lo fija la prueba del tope de crédito.
    [$comprador, $tendero, $repartidor] = [Personas::con(1), Personas::con(2), Personas::con(3)];

    $req = Request::create('/v1/login', 'POST');

    foreach ([
        [$comprador, 'buyer', 'buyer'],
        [$tendero, 'owner.businesses', 'owner'],
        [$repartidor, 'domiciliary.businesses', 'domiciliary'],
    ] as [$u, $carga, $clave]) {
        $fresco = User::find($u->getKey());
        $fresco->load($carga);

        $forma = (new UsuarioResource($fresco))->toArray($req);

        // La app elige la pantalla de arranque con esta clave: una lista solo de columnas la tiraba.
        expect(array_key_exists($clave, $forma))->toBeTrue(
            "El rol {$fresco->rol} pierde «{$clave}», que es lo que la app usa para elegir pantalla",
        );

        expect($forma[$clave])->not->toBeNull()
            ->and($forma[$clave])->toEqual($fresco->toArray()[$clave]);
    }
});

it('una columna nueva en buyer, owner, domiciliary o business NO sale tampoco', function () {
    [$comprador, $tendero, $repartidor] = losTresRolesDelLogin();

    foreach ([Buyer::class, Owner::class, Domiciliary::class, Business::class] as $modelo) {
        columnaNuevaAlLeer($modelo, 'campo_colado', 'no deberia salir');
    }

    $req = Request::create('/v1/login', 'POST');

    foreach ([
        [$comprador, 'buyer', 'buyer'],
        [$tendero, 'owner.businesses', 'owner'],
        [$repartidor, 'domiciliary.businesses', 'domiciliary'],
    ] as [$u, $carga, $clave]) {
        $fresco = User::find($u->getKey());
        $fresco->load($carga);

        $forma = (new UsuarioResource($fresco))->toArray($req);

        expect($forma[$clave] ?? [])->not->toHaveKey('campo_colado');

        foreach ($forma[$clave]['businesses'] ?? [] as $b) {
            expect($b)->not->toHaveKey('campo_colado');
        }

        // Control: el modelo sí la trae; sin esto pasaría aunque no hubiera llegado.
        expect($fresco->{$clave}->campo_colado)->toBe('no deberia salir');
    }
});

it('el tope de credito de la tienda YA NO viaja al tendero ni al domiciliario', function () {
    [, $tendero, $repartidor] = losTresRolesDelLogin(['credit_debt_cap' => 750000]);

    $req = Request::create('/v1/login', 'POST');

    foreach ([[$tendero, 'owner.businesses', 'owner'],
        [$repartidor, 'domiciliary.businesses', 'domiciliary']] as [$u, $carga, $clave]) {
        $fresco = User::find($u->getKey());
        $fresco->load($carga);

        $forma = (new UsuarioResource($fresco))->toArray($req);
        $negocios = $forma[$clave]['businesses'] ?? [];

        expect($negocios)->not->toBeEmpty();
        expect($negocios[0])->not->toHaveKey('credit_debt_cap');

        // Control: el tope está puesto en la base, así que falta por la lista blanca y no por el dato.
        expect($negocios[0])->toHaveKey('max_courier_cash');
    }
});

it('el usuario del panel sale sin esas tres claves, igual que antes', function () {
    $admin = Personas::con(4, ['area' => 'sistema']);

    $forma = (new UsuarioResource(User::find($admin->getKey())))
        ->toArray(Request::create('/v1/profile', 'GET'));

    expect($forma)->not->toHaveKey('buyer');
    expect($forma)->not->toHaveKey('owner');
    expect($forma)->not->toHaveKey('domiciliary');
});

it('sigue sin salir la contrasena ni el secreto de dos factores', function () {
    $u = Personas::con(1);

    $forma = (new UsuarioResource(User::find($u->getKey())))
        ->toArray(Request::create('/v1/profile', 'GET'));

    foreach (['password', 'remember_token', 'two_factor_secret',
        'two_factor_recovery_codes', 'area'] as $prohibido) {
        expect($forma)->not->toHaveKey($prohibido);
    }
});
