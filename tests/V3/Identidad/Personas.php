<?php

declare(strict_types=1);

namespace Tests\V3\Identidad;

use App\Models\Area;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Arma personas V3 con su perfil y su rol, igual que el panel; todo se deshace con la transacción.
final class Personas
{
    public const CLAVE = 'clave-solo-de-pruebas';

    /** @param array{nivel?: string, area?: string} $opciones */
    public static function con(int $rol, array $opciones = []): User
    {
        $usuario = User::create([
            'name' => 'Persona Prueba '.$rol,
            'email' => 'v3-'.Str::lower(Str::random(10)).'@pruebas.vecipaya.com',
            'password' => Hash::make(self::CLAVE),
            'state' => true,
            'email_verified_at' => now(),
        ]);

        self::darRol($usuario, $rol, $opciones);

        return $usuario->fresh();
    }

    /** @param array{nivel?: string, area?: string} $opciones */
    public static function darRol(User $usuario, int $rol, array $opciones = []): void
    {
        $id = (int) $usuario->getKey();
        $vinculos = app(VinculosDelRol::class);
        $vinculos->crearPerfilSiFalta($id, $rol);
        $ambito = ['nivel' => $opciones['nivel'] ?? Area::NIVEL_GESTOR];

        if ($rol === RolesDelUsuario::ADMIN) {
            $area = Area::where('code', $opciones['area'] ?? 'sistema')->value('id');
            DB::table('users')->where('id', $id)->update(['area_id' => $area]);
        }

        if ($rol === RolesDelUsuario::NEGOCIO) {
            $ambito['business_id'] = self::negocio();
        }

        if (in_array($rol, VinculosDelRol::ROLES_DE_CONJUNTO, true)) {
            $ambito['complex_id'] = self::conjunto();
            $vinculos->ponerEnConjunto($id, $ambito['complex_id'], $rol);
        }

        app(RolesDelUsuario::class)->asignar($usuario, $rol, $ambito);
    }

    public static function negocio(): int
    {
        $organizacion = DB::table('organizations')->insertGetId([
            'legal_name' => 'Negocio V3 Prueba SAS',
            'country_id' => DB::table('countries')->orderBy('id')->value('id'),
        ]);

        return (int) DB::table('businesses')->insertGetId([
            'name' => 'Tienda V3 Prueba',
            'organization_id' => $organizacion,
        ]);
    }

    public static function conjunto(): int
    {
        return (int) DB::table('residential_complexes')->insertGetId(['name' => 'Conjunto V3 Prueba']);
    }
}
