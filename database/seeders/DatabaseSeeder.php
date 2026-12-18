<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    // Sin ellos no hay Bogotá ni medios de pago y `v3:cuentas-de-prueba` no puede armar la tienda.
    private const CATALOGOS_V3 = ['countries', 'municipalities', 'payment_methods', 'business_categories', 'document_types'];

    // La base se siembra con `semilla_referencia.sql` y las cuentas de prueba.
    public function run(): void
    {
        $vacios = array_values(array_filter(self::CATALOGOS_V3, fn (string $t) => ! DB::table($t)->exists()));

        if ($vacios !== []) {
            throw new RuntimeException('Faltan los catálogos de referencia ('.implode(', ', $vacios).'). Cárgalos con el rol '
                .'migrador: psql -f database/v3/semilla_referencia.sql (lo hace scripts/v3-local.ps1).');
        }

        $this->command?->info('Catálogos de referencia: listos.');

        $salida = Artisan::call('v3:cuentas-de-prueba', ['--conexion' => DB::getDefaultConnection()]);
        $this->command?->getOutput()->write(Artisan::output());

        if ($salida !== 0) {
            throw new RuntimeException('No se crearon las cuentas de prueba: define V3_CLAVE_DE_PRUEBA (12 caracteres o '
                .'más) en tu sesión y vuelve a correr `php artisan db:seed`.');
        }
    }
}
