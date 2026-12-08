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

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->sembrarLaV3();

            return;
        }

        $this->call([
            AliasSeeder::class,
            RolesAndPermissionsSeeder::class,
            TenderoPermissionsSeeder::class,
            CountrySeeder::class,
            DepartmentSeeder::class,
            MunicipalitySeeder::class,
            CategoryBusinessSeeder::class,
            CategorySeeder::class,
            PaymentSeeder::class,
            DocumentTypeSeeder::class,
            DomiciliarioPermissionsSeeder::class,
            CompradorPermissionsSeeder::class,
            UsersSeeder::class,
        ]);
    }

    // La V3 se siembra con `semilla_referencia.sql` y las cuentas de prueba, no con lo de MySQL.
    private function sembrarLaV3(): void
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
