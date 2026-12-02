<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Area;
use App\Models\Owner\Owner;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CuentasDePruebaV3 extends Command
{
    public const NEGOCIO = 'Tienda Prueba';

    public const CONJUNTO = 'Conjunto Prueba';

    /** @var array<string, array{0: string, 1: int}> correo => [nombre, rol de la app] */
    public const CUENTAS = [
        'comprador@vecipaya.test' => ['Vecina Prueba', 1],
        'negocio@vecipaya.test' => ['Tendero Prueba', 2],
        'domiciliario@vecipaya.test' => ['Domiciliario Prueba', 3],
        'admin@vecipaya.test' => ['Administradora Prueba', 4],
        'dueno-conjunto@vecipaya.test' => ['Administrador Conjunto Prueba', 5],
        'celador@vecipaya.test' => ['Celador Prueba', 6],
        'inversionista@vecipaya.test' => ['Inversionista Prueba', 7],
    ];

    protected $signature = 'v3:cuentas-de-prueba {--conexion=pgsql_v3 : Conexión V3 donde se crean}';

    protected $description = 'Crea o repone una cuenta de prueba por rol en la base V3 (clave en V3_CLAVE_DE_PRUEBA)';

    public function handle(RolesDelUsuario $roles, VinculosDelRol $vinculos): int
    {
        if (app()->isProduction()) {
            $this->error('Las cuentas de prueba no se crean en producción.');

            return self::FAILURE;
        }

        $clave = (string) config('database.v3_clave_de_prueba');

        if (mb_strlen($clave) < 12) {
            $this->error('Define V3_CLAVE_DE_PRUEBA (12 caracteres o más) en tu sesión antes de correrlo.');

            return self::FAILURE;
        }

        // Modelos, servicios y DB::table van todos a la V3 mientras corre el comando.
        DB::setDefaultConnection((string) $this->option('conexion'));

        DB::transaction(function () use ($roles, $vinculos, $clave) {
            $negocio = $this->negocio();
            $conjunto = $this->conjunto();
            $area = Area::where('code', 'sistema')->value('id');

            foreach (self::CUENTAS as $email => [$nombre, $rol]) {
                $usuario = User::updateOrCreate(['email' => $email], [
                    'name' => $nombre,
                    'password' => Hash::make($clave),
                    'state' => true,
                    'email_verified_at' => now(),
                    'must_change_password' => false,
                ]);

                $usuario->forceFill(['area_id' => $rol === RolesDelUsuario::ADMIN ? $area : null])->save();
                $vinculos->crearPerfilSiFalta((int) $usuario->getKey(), $rol);

                if (in_array($rol, VinculosDelRol::ROLES_DE_CONJUNTO, true)) {
                    $vinculos->ponerEnConjunto((int) $usuario->getKey(), $conjunto, $rol);
                }

                if ($rol === RolesDelUsuario::NEGOCIO) {
                    $owner = Owner::where('user_id', $usuario->getKey())->firstOrFail();
                    DB::table('business_owners')->updateOrInsert(
                        ['owner_id' => $owner->getKey(), 'business_id' => $negocio],
                        ['status' => 1],
                    );
                }

                $roles->cambiar($usuario, $rol, ['business_id' => $negocio, 'complex_id' => $conjunto]);
            }
        });

        $this->table(['Correo', 'Rol'], array_map(
            fn (string $email) => [$email, self::CUENTAS[$email][1]],
            array_keys(self::CUENTAS),
        ));
        $this->line('La clave es la de V3_CLAVE_DE_PRUEBA; no se guarda en ningún archivo.');

        return self::SUCCESS;
    }

    private function negocio(): int
    {
        $id = DB::table('businesses')->where('name', self::NEGOCIO)->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        $organizacion = DB::table('organizations')->insertGetId([
            'legal_name' => self::NEGOCIO.' SAS',
            'country_id' => DB::table('countries')->orderBy('id')->value('id'),
        ]);

        return (int) DB::table('businesses')->insertGetId([
            'name' => self::NEGOCIO,
            'organization_id' => $organizacion,
            'business_category_id' => DB::table('business_categories')->where('id', 1)->value('id'),
        ]);
    }

    private function conjunto(): int
    {
        $id = DB::table('residential_complexes')->where('name', self::CONJUNTO)->value('id');

        return (int) ($id ?? DB::table('residential_complexes')->insertGetId(['name' => self::CONJUNTO]));
    }
}
