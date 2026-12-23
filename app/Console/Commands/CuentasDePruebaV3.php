<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Area;
use App\Models\Business;
use App\Models\Conjunto\ComplexTower;
use App\Models\Conjunto\ComplexUnit;
use App\Models\Domiciliary;
use App\Models\Owner\Owner;
use App\Models\Product\Category;
use App\Models\User;
use App\Services\CatalogoDeProductos;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use App\Support\UnidadDeVenta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CuentasDePruebaV3 extends Command
{
    public const NEGOCIO = 'Tienda de prueba';

    // El nombre con que lo creaba la versión anterior del comando: se reutiliza, no se duplica.
    private const NEGOCIO_ANTES = 'Tienda Prueba';

    // Centro de Bogotá: la tienda tiene que salir en «negocios cercanos» desde la app.
    private const LATITUD = 4.6097100;

    private const LONGITUD = -74.0817500;

    public const CONJUNTO = 'Conjunto Prueba';

    // Torres y apartamentos reales: sin ellos la app no ofrece qué elegir al guardar la dirección.
    /** @var list<array{0: string, 1: list<string>}> */
    public const TORRES = [
        ['1', ['101', '102', '201', '202']],
        ['2', ['301', '302', '401', '402']],
    ];

    // Códigos 200… (uso interno de tienda): no chocan con ningún producto real del catálogo.
    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: int, 5: int, 6: int|null}> */
    public const SURTIDO = [
        ['2000000000017', 'Arroz blanco 500 g', 'Abarrotes', 'unidad', 3500, 40, null],
        ['2000000000024', 'Aceite de girasol 1 L', 'Abarrotes', 'unidad', 9800, 15, null],
        ['2000000000031', 'Huevos AA x 30', 'Lácteos y Huevos', 'unidad', 18000, 10, null],
        ['2000000000048', 'Leche entera 1 L', 'Lácteos y Huevos', 'unidad', 4200, 24, 10],
        ['2000000000055', 'Pan tajado 500 g', 'Panadería', 'unidad', 6500, 8, null],
        ['2000000000062', 'Gaseosa 1,5 L', 'Bebidas', 'unidad', 5500, 20, null],
        ['2000000000079', 'Jabón de barra', 'Aseo y Limpieza', 'unidad', 2800, 30, null],
        ['2000000000086', 'Queso campesino', 'Lácteos y Huevos', 'libra', 9000, 6, null],
        ['2000000000093', 'Carne molida de res', 'Carnes y Embutidos', 'libra', 14000, 4, null],
        ['2000000000109', 'Frijol cargamanto', 'Abarrotes', 'libra', 6000, 10, null],
        ['2000000000116', 'Papa pastusa', 'Frutas y Verduras', 'kg', 3200, 25, null],
        ['2000000000123', 'Aceite a granel', 'Abarrotes', 'litro', 8800, 10, null],
    ];

    /** @var array<string, array{0: string, 1: int}> correo => [nombre, rol de la app] */
    public const CUENTAS = [
        'comprador@vecipaya.test' => ['Vecina Prueba', 1],
        'negocio@vecipaya.test' => ['Dueño Prueba', 2],
        'domiciliario@vecipaya.test' => ['Domiciliario Prueba', 3],
        'admin@vecipaya.test' => ['Administradora Prueba', 4],
        'dueno-conjunto@vecipaya.test' => ['Administrador Conjunto Prueba', 5],
        'celador@vecipaya.test' => ['Celador Prueba', 6],
        'inversionista@vecipaya.test' => ['Inversionista Prueba', 7],
    ];

    protected $signature = 'v3:cuentas-de-prueba {--conexion=pgsql_v3 : Conexión V3 donde se crean}';

    protected $description = 'Crea o repone una cuenta de prueba por rol en la base V3 (clave en V3_CLAVE_DE_PRUEBA)';

    public function handle(RolesDelUsuario $roles, VinculosDelRol $vinculos, CatalogoDeProductos $catalogo): int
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

        DB::transaction(function () use ($roles, $vinculos, $clave, $catalogo) {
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

                if ($rol === RolesDelUsuario::DOMICILIARIO) {
                    DB::table('business_couriers')->updateOrInsert(
                        ['business_id' => $negocio, 'courier_id' => Domiciliary::where('user_id', $usuario->getKey())->value('id')],
                        ['status' => 1],
                    );
                }
            }

            $this->surtido($catalogo, $negocio, (int) User::where('email', 'negocio@vecipaya.test')->value('id'));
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
        $negocio = Business::whereIn('name', [self::NEGOCIO, self::NEGOCIO_ANTES])->orderBy('id')->first()
            ?? new Business;

        // Por el modelo: así nace (o se corrige) con su organización, en COP y hora de Bogotá.
        $negocio->fill([
            'name' => self::NEGOCIO,
            'address' => 'Carrera 7 # 12-20, Bogotá',
            'latitude' => self::LATITUD,
            'longitude' => self::LONGITUD,
            'municipality_id' => DB::table('municipalities')->where('name', 'Bogotá')->value('id'),
            'type' => 1,
            'state' => true,
            'accepting_orders' => true,
        ])->save();

        return (int) $negocio->getKey();
    }

    // Repetir lo deja igual: el producto se busca por su código y el saldo se ajusta al mismo número.
    private function surtido(CatalogoDeProductos $catalogo, int $negocio, int $dueno): void
    {
        foreach (self::SURTIDO as [$codigo, $nombre, $categoria, $unidad, $precio, $saldo, $vence]) {
            $categoriaId = (int) Category::firstOrCreate(
                ['name' => $categoria],
                ['status' => 1, 'business_category_id' => 1],
            )->id;
            DB::table('category_business_categories')->insertOrIgnore([
                'category_id' => $categoriaId,
                'business_category_id' => 1,
            ]);

            $producto = $catalogo->proponer(['name' => $nombre, 'barcode' => $codigo, 'category_id' => $categoriaId], 'equipo');

            $catalogo->agregarATienda($negocio, (int) $producto->id, (float) $precio, (float) $saldo, array_filter([
                'sale_unit' => $unidad,
                'por_valor' => $unidad === UnidadDeVenta::LITRO ? true : null,
                'expiration_date' => $vence ? now()->addDays($vence)->toDateString() : null,
            ], fn ($v) => $v !== null), $dueno);
        }
    }

    private function conjunto(): int
    {
        $id = DB::table('residential_complexes')->where('name', self::CONJUNTO)->value('id');

        $id = (int) ($id ?? DB::table('residential_complexes')->insertGetId(['name' => self::CONJUNTO]));

        foreach (self::TORRES as [$codigo, $unidades]) {
            $torre = ComplexTower::firstOrCreate(
                ['complex_id' => $id, 'code' => $codigo],
                ['name' => 'Torre '.$codigo],
            );
            foreach ($unidades as $unidad) {
                ComplexUnit::firstOrCreate(['complex_id' => $id, 'tower_id' => $torre->id, 'unit_code' => $unidad]);
            }
        }

        return $id;
    }
}
