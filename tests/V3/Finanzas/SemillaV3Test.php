<?php

declare(strict_types=1);

use App\Console\Commands\CuentasDePruebaV3;
use App\Models\User;
use Database\Seeders\SemillaDeMysql;

it('db:seed en la V3 revisa los catálogos y repone las cuentas de prueba', function () {
    config(['database.v3_clave_de_prueba' => 'una-clave-de-prueba-larga']);

    $this->artisan('db:seed', ['--database' => 'pgsql_v3'])->assertSuccessful();
    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    foreach (array_keys(CuentasDePruebaV3::CUENTAS) as $email) {
        expect(User::where('email', $email)->count())->toBe(1);
    }
});

it('db:seed en la V3 sin la clave de prueba se niega con un mensaje claro', function () {
    config(['database.v3_clave_de_prueba' => null]);

    expect(fn () => $this->artisan('db:seed', ['--database' => 'pgsql_v3'])->run())
        ->toThrow(RuntimeException::class, 'V3_CLAVE_DE_PRUEBA');
});

it('una semilla de MySQL en la V3 se niega en vez de caerse con una tabla que no existe', function () {
    expect(fn () => $this->artisan('db:seed', ['--database' => 'pgsql_v3', '--class' => 'UsersSeeder'])->run())
        ->toThrow(RuntimeException::class, SemillaDeMysql::EN_LA_V3);
});
