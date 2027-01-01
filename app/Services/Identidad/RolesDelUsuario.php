<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/** Lee y asigna los roles V3 y los traduce al `rol` único que ve la app (ADR-002). */
class RolesDelUsuario
{
    public const COMPRADOR = 1;

    public const NEGOCIO = 2;

    public const DOMICILIARIO = 3;

    public const ADMIN = 4;

    public const DUENO_DE_CONJUNTO = 5;

    public const CELADOR = 6;

    public const INVERSIONISTA = 7;

    public const ROLES = [1, 2, 3, 4, 5, 6, 7];

    // De mayor a menor alcance: con varios roles, la app ve el primero que tenga.
    public const PRIORIDAD = [4, 7, 5, 6, 2, 3, 1];

    /** @var array<string, array<string, int>> ámbito => nombre V3 => rol de la app */
    private const ORIGEN = [
        'platform' => [
            'admin_gestor' => 4,
            'admin_consulta' => 4,
            'investor' => 7,
            'courier' => 3,
            'buyer' => 1,
        ],
        // El administrador de la tienda entra al mismo panel; lo que ve lo recorta EnsureBusinessOwner.
        'business' => ['owner' => 2, 'manager' => 2],
        'complex' => ['complex_admin' => 5, 'guard' => 6],
    ];

    private const TABLA = [
        'platform' => 'user_roles',
        'business' => 'business_memberships',
        'complex' => 'complex_role_memberships',
    ];

    // Los nombres que guardaba la tabla `rol` de MySQL; la app los mostraba tal cual.
    private const NOMBRES = [
        1 => 'comprador',
        2 => 'tendero',
        3 => 'domiciliario',
        4 => 'admin',
        5 => 'dueno_conjunto',
        6 => 'celador',
        7 => 'inversionista',
    ];

    /** @var array<string, int> */
    private static array $ids = [];

    public static function nombreDelRol(?int $rol): ?string
    {
        return $rol === null ? null : (self::NOMBRES[$rol] ?? null);
    }

    /** @return list<string> roles V3 de la persona, como «ámbito:nombre» */
    public function rolesDe(int $userId): array
    {
        $partes = [];
        $ligados = [];

        foreach (self::TABLA as $ambito => $tabla) {
            $activa = $ambito === 'platform' ? '' : ' AND m.is_active';
            $partes[] = "SELECT '{$ambito}' AS scope, r.name FROM {$tabla} m"
                ." JOIN roles r ON r.id = m.role_id WHERE m.user_id = ?{$activa}";
            $ligados[] = $userId;
        }

        return array_values(array_unique(array_map(
            fn ($f) => $f->scope.':'.$f->name,
            DB::select(implode(' UNION ALL ', $partes), $ligados),
        )));
    }

    /**
     * Los roles de varias personas en una consulta: la lista de pedidos leía el rol de cada comprador.
     *
     * @param  list<int>  $userIds
     * @return array<int, list<string>> id => roles como «ámbito:nombre»
     */
    public function rolesDeVarios(array $userIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        if ($ids === []) {
            return [];
        }

        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $partes = [];
        $ligados = [];
        foreach (self::TABLA as $ambito => $tabla) {
            $activa = $ambito === 'platform' ? '' : ' AND m.is_active';
            $partes[] = "SELECT m.user_id, '{$ambito}' AS scope, r.name FROM {$tabla} m"
                ." JOIN roles r ON r.id = m.role_id WHERE m.user_id IN ({$marcas}){$activa}";
            array_push($ligados, ...$ids);
        }

        $roles = array_fill_keys($ids, []);
        foreach (DB::select(implode(' UNION ALL ', $partes), $ligados) as $f) {
            $roles[(int) $f->user_id][] = $f->scope.':'.$f->name;
        }

        return array_map(fn (array $r) => array_values(array_unique($r)), $roles);
    }

    public function rolDe(int $userId): ?int
    {
        return self::elegir($this->rolesDe($userId));
    }

    /** @param list<string> $roles */
    public static function elegir(array $roles): ?int
    {
        $tiene = [];

        foreach ($roles as $rol) {
            [$ambito, $nombre] = explode(':', $rol, 2) + [1 => ''];
            $codigo = self::ORIGEN[$ambito][$nombre] ?? null;

            if ($codigo !== null) {
                $tiene[$codigo] = true;
            }
        }

        foreach (self::PRIORIDAD as $codigo) {
            if (isset($tiene[$codigo])) {
                return $codigo;
            }
        }

        return null;
    }

    /** @param list<string> $roles */
    public static function nivelDeAdmin(array $roles): string
    {
        // Sin rol de admin el nivel no aplica; «gestor» es lo que la columna guardaba por defecto.
        return in_array('platform:admin_consulta', $roles, true) && ! in_array('platform:admin_gestor', $roles, true)
            ? Area::NIVEL_CONSULTA
            : Area::NIVEL_GESTOR;
    }

    /** El `rol` de la app calculado en SQL, para listados que filtran u ordenan por él. */
    public static function sqlDelRol(string $columnaId): string
    {
        self::columnaValida($columnaId);
        $partes = [];

        foreach (self::TABLA as $ambito => $tabla) {
            $casos = '';
            foreach (self::ORIGEN[$ambito] as $nombre => $codigo) {
                $casos .= " WHEN '{$nombre}' THEN ".array_search($codigo, self::PRIORIDAD, true);
            }
            $activa = $ambito === 'platform' ? '' : ' AND m.is_active';
            $partes[] = "SELECT CASE r.name{$casos} END AS p FROM {$tabla} m"
                ." JOIN roles r ON r.id = m.role_id WHERE m.user_id = {$columnaId}{$activa}";
        }

        $final = '';
        foreach (self::PRIORIDAD as $i => $codigo) {
            $final .= " WHEN {$i} THEN {$codigo}";
        }

        return "(SELECT CASE MIN(x.p){$final} END FROM (".implode(' UNION ALL ', $partes).') x)';
    }

    // Del equipo de una tienda y dueño de ninguna: el panel la llama «Administrador de tienda».
    public static function sqlEsAdministradorDeTienda(string $columnaId): string
    {
        self::columnaValida($columnaId);
        $con = fn (string $rol) => 'EXISTS (SELECT 1 FROM business_memberships m JOIN roles r ON r.id = m.role_id'
            ." WHERE m.user_id = {$columnaId} AND m.is_active AND r.scope = 'business' AND r.name = '{$rol}')";

        return '('.$con('manager').' AND NOT '.$con('owner').')';
    }

    /** @param  array{nivel?: ?string, business_id?: ?int, complex_id?: ?int}  $ambito */
    public function asignar(User|int $usuario, int $rol, array $ambito = []): void
    {
        $userId = $this->id($usuario);

        match ($rol) {
            self::COMPRADOR => $this->dePlataforma($userId, 'buyer'),
            self::DOMICILIARIO => $this->dePlataforma($userId, 'courier'),
            self::INVERSIONISTA => $this->dePlataforma($userId, 'investor'),
            self::ADMIN => $this->ponerNivelDeAdmin($userId, $ambito['nivel'] ?? Area::NIVEL_GESTOR),
            self::NEGOCIO => $this->deNegocio($userId, $ambito['business_id'] ?? null),
            self::DUENO_DE_CONJUNTO => $this->deConjunto($userId, 'complex_admin', $ambito['complex_id'] ?? null),
            self::CELADOR => $this->deConjunto($userId, 'guard', $ambito['complex_id'] ?? null),
            default => throw new InvalidArgumentException("Rol desconocido: {$rol}"),
        };

        $this->olvidar($usuario);
    }

    // Como lo hacía la columna: al cambiar de rol la persona queda con uno solo.
    /** @param  array{nivel?: ?string, business_id?: ?int, complex_id?: ?int}  $ambito */
    public function cambiar(User|int $usuario, int $rol, array $ambito = []): void
    {
        $userId = $this->id($usuario);

        DB::table('user_roles')->where('user_id', $userId)->delete();

        if (! in_array($rol, [self::DUENO_DE_CONJUNTO, self::CELADOR], true)) {
            DB::table('complex_role_memberships')->where('user_id', $userId)->update(['is_active' => false]);
        }

        $this->asignar($usuario, $rol, $ambito);
    }

    /** El `access_level` de la app calculado en SQL, igual que nivelDeAdmin(). */
    public static function sqlDelNivel(string $columnaId): string
    {
        self::columnaValida($columnaId);
        $tiene = fn (string $rol) => 'EXISTS (SELECT 1 FROM user_roles m JOIN roles r ON r.id = m.role_id'
            ." WHERE m.user_id = {$columnaId} AND r.scope = 'platform' AND r.name = '{$rol}')";

        return '(CASE WHEN '.$tiene('admin_consulta').' AND NOT '.$tiene('admin_gestor')
            ." THEN '".Area::NIVEL_CONSULTA."' ELSE '".Area::NIVEL_GESTOR."' END)";
    }

    /** Gestor o consulta: son dos roles de plataforma y solo uno queda puesto. */
    public function ponerNivelDeAdmin(User|int $usuario, string $nivel): void
    {
        $userId = $this->id($usuario);
        $nombre = $nivel === Area::NIVEL_CONSULTA ? 'admin_consulta' : 'admin_gestor';
        $otro = $nombre === 'admin_gestor' ? 'admin_consulta' : 'admin_gestor';

        DB::table('user_roles')->where('user_id', $userId)
            ->where('role_id', $this->idDelRol('platform', $otro))->delete();
        $this->dePlataforma($userId, $nombre);
        $this->olvidar($usuario);
    }

    /** @return list<string> nombres de los negocios que la persona administra como dueña */
    public function negociosQueAdministra(int $userId): array
    {
        return DB::table('business_memberships as m')
            ->join('businesses as b', 'b.id', '=', 'm.business_id')
            ->where('m.user_id', $userId)
            ->where('m.is_active', true)
            ->where('m.role_id', $this->idDelRol('business', 'owner'))
            ->orderBy('b.name')
            ->pluck('b.name')
            ->all();
    }

    public function idDelRol(string $ambito, string $nombre): int
    {
        $clave = "{$ambito}:{$nombre}";

        if (! isset(self::$ids[$clave])) {
            $id = DB::table('roles')->where('scope', $ambito)->where('name', $nombre)->value('id');

            if ($id === null) {
                throw new RuntimeException("Falta el rol {$clave} en el catálogo; corre las migraciones V3.");
            }

            self::$ids[$clave] = (int) $id;
        }

        return self::$ids[$clave];
    }

    // El chat guardaba el número de rol de la app; en la V3 `role_id` apunta al catálogo `roles`.
    public function idEnLaV3(int $rol): int
    {
        foreach (self::ORIGEN as $ambito => $nombres) {
            $nombre = array_search($rol, $nombres, true);

            if ($nombre !== false) {
                return $this->idDelRol($ambito, (string) $nombre);
            }
        }

        return $this->idDelRol('platform', 'buyer');
    }

    public function rolDeLaV3(int $id): ?int
    {
        foreach (self::ORIGEN as $ambito => $nombres) {
            foreach ($nombres as $nombre => $rol) {
                if ($this->idDelRol($ambito, $nombre) === $id) {
                    return $rol;
                }
            }
        }

        return null;
    }

    private function dePlataforma(int $userId, string $nombre): void
    {
        DB::table('user_roles')->insertOrIgnore([
            'user_id' => $userId,
            'role_id' => $this->idDelRol('platform', $nombre),
        ]);
    }

    private function deNegocio(int $userId, ?int $businessId): void
    {
        // Sin negocio no hay fila que escribir: el rol 2 aparece cuando se le vincula uno.
        if (! $businessId) {
            return;
        }

        DB::table('business_memberships')->updateOrInsert(
            ['business_id' => $businessId, 'user_id' => $userId, 'role_id' => $this->idDelRol('business', 'owner')],
            ['is_active' => true],
        );
    }

    private function deConjunto(int $userId, string $nombre, ?int $complexId): void
    {
        if (! $complexId) {
            throw new InvalidArgumentException('El rol de conjunto necesita el conjunto.');
        }

        $roleId = $this->idDelRol('complex', $nombre);

        // Alguien pertenece a un solo conjunto con un solo rol, como en complex_staff.
        DB::table('complex_role_memberships')->where('user_id', $userId)
            ->where(fn ($q) => $q->where('complex_id', '!=', $complexId)->orWhere('role_id', '!=', $roleId))
            ->update(['is_active' => false]);

        DB::table('complex_role_memberships')->updateOrInsert(
            ['complex_id' => $complexId, 'user_id' => $userId, 'role_id' => $roleId],
            ['is_active' => true],
        );
    }

    // La columna va pegada al SQL: solo se acepta un identificador simple, nunca un dato.
    private static function columnaValida(string $columnaId): void
    {
        if (! preg_match('/^[a-z_]+(\.[a-z_]+)?$/', $columnaId)) {
            throw new InvalidArgumentException("Columna no válida: {$columnaId}");
        }
    }

    private function id(User|int $usuario): int
    {
        return $usuario instanceof User ? (int) $usuario->getKey() : $usuario;
    }

    private function olvidar(User|int $usuario): void
    {
        if ($usuario instanceof User) {
            $usuario->olvidarRoles();
        }
    }
}
