<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\Equipo\AsignarTiendasRequest;
use App\Http\Requests\Negocio\Equipo\BitacoraRequest;
use App\Http\Requests\Negocio\Equipo\ClaveProvisionalRequest;
use App\Http\Requests\Negocio\Equipo\CrearAdministradorRequest;
use App\Http\Requests\Negocio\Equipo\PermisosDelAdministradorRequest;
use App\Models\User;
use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\NegocioDelUsuario;
use App\Services\Negocios\BitacoraDelNegocio;
use App\Services\Negocios\PermisosDelAdministrador;
use App\Support\PaginaOpcional;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Los administradores del dueño: los crea, elige sus tiendas, cambia su clave y ve lo que hicieron.
class EquipoDelNegocioController extends Controller
{
    public function __construct(
        private NegocioDelUsuario $negocios,
        private RolesDelUsuario $roles,
        private EmpleadoComoCliente $empleados,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tiendas = $this->tiendasDelDueno($request);
        $filas = DB::table('business_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.role_id', $this->rolAdministrador())
            ->whereIn('m.business_id', $tiendas->keys())
            ->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.email', 'u.phone', 'u.must_change_password', 'm.business_id', 'm.is_active', 'm.permissions', 'm.last_seen_at']);
        $abierta = (int) $request->attributes->get('busines_id');

        $equipo = $filas->groupBy('id')->map(fn ($suyas) => [
            'user_id' => (int) $suyas->first()->id,
            'name' => $suyas->first()->name,
            'email' => $suyas->first()->email,
            'phone' => $suyas->first()->phone,
            'clave_provisional' => (bool) $suyas->first()->must_change_password,
            'tiendas' => $suyas->where('is_active', true)->pluck('business_id')->map(fn ($id) => (int) $id)->sort()->values(),
            'activo' => $suyas->contains('is_active', true),
            // Los de la tienda abierta, que es la que cambia el PUT; null si no entra a esta.
            'permisos' => ($aqui = $suyas->first(fn ($m) => (int) $m->business_id === $abierta && $m->is_active))
                ? PermisosDelAdministrador::leer($aqui->permissions) : null,
            'permisos_por_tienda' => $suyas->where('is_active', true)
                ->mapWithKeys(fn ($m) => [(int) $m->business_id => PermisosDelAdministrador::leer($m->permissions)]),
            'ultima_vez' => ($visto = $suyas->max('last_seen_at')) ? Carbon::parse($visto)->toIso8601String() : null,
        ])->values();

        return response()->json([
            'data' => $equipo,
            'tiendas' => $tiendas->map(fn ($nombre, $id) => ['id' => $id, 'name' => $nombre])->values(),
        ]);
    }

    public function crear(CrearAdministradorRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $tiendas = $this->soloSuyas($request, $datos['tiendas']);

        $user = DB::transaction(function () use ($datos, $tiendas) {
            $user = User::create([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'password' => Hash::make($datos['password']),
                'phone' => $datos['phone'] ?? null,
                'state' => true,
                // La cuenta la crea el dueño, que responde por esa persona: no espera un enlace de correo.
                'email_verified_at' => now(),
            ]);
            // La clave la puso el dueño: hasta que ponga la suya, el administrador no pasa de «Crea tu clave».
            $user->forceFill(['must_change_password' => true])->save();
            $this->ponerEn((int) $user->user_id, $tiendas);

            return $user;
        });

        return response()->json([
            'message' => 'Administrador creado. Ya puede entrar con ese correo y la clave que le diste.',
            'user_id' => (int) $user->user_id,
        ], 201);
    }

    public function asignar(AsignarTiendasRequest $request, int $userId): JsonResponse
    {
        $this->delEquipo($request, $userId);
        $tiendas = $this->soloSuyas($request, $request->validated('tiendas'));
        $this->ponerEn($userId, $tiendas, $this->tiendasDelDueno($request)->keys()->all());

        // Sin tiendas queda por fuera ya, no cuando se le venza la sesión.
        if ($tiendas === [] && $this->negocios->negociosDelPanel($userId)->isEmpty()) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();
        }

        return response()->json([
            'message' => $tiendas === [] ? 'Administrador desactivado.' : 'Tiendas actualizadas.',
            'tiendas' => $tiendas,
        ]);
    }

    public function permisos(PermisosDelAdministradorRequest $request, int $userId): JsonResponse
    {
        $this->delEquipo($request, $userId);
        $negocioId = (int) $request->attributes->get('busines_id');
        $entra = DB::table('business_memberships')->where('user_id', $userId)->where('business_id', $negocioId)
            ->where('role_id', $this->rolAdministrador())->where('is_active', true)->exists();
        abort_unless($entra, 422, 'Ese administrador no entra a esta tienda. Dale la tienda primero.');

        // El cambio y su renglón en la bitácora van juntos: uno sin el otro engaña al dueño.
        $permisos = DB::transaction(function () use ($request, $userId, $negocioId) {
            $permisos = PermisosDelAdministrador::guardar($userId, $negocioId, $request->validated('permisos'));
            BitacoraDelNegocio::anotarDelDueno($request, $negocioId, ['administrador' => $userId, 'permisos' => $permisos]);

            return $permisos;
        });

        return response()->json(['message' => 'Permisos guardados.', 'user_id' => $userId, 'permisos' => $permisos]);
    }

    public function clave(ClaveProvisionalRequest $request, int $userId): JsonResponse
    {
        $this->delEquipo($request, $userId);
        $user = User::findOrFail($userId);
        $user->forceFill(['password' => Hash::make($request->validated('password')), 'must_change_password' => true])->save();
        // La clave vieja deja de servir en todos sus aparatos.
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();

        return response()->json(['message' => 'Clave provisional puesta. Al entrar tendrá que crear la suya.']);
    }

    public function bitacora(BitacoraRequest $request): JsonResponse
    {
        $datos = $request->validated();
        // Con cursor, por tandas del más nuevo hacia atrás; `pagina`/`por_pagina` siguen como antes.
        if (PaginaOpcional::pideTanda($request)) {
            return response()->json(BitacoraDelNegocio::porCursor($request, (int) $request->attributes->get('busines_id'),
                isset($datos['user_id']) ? (int) $datos['user_id'] : null, $datos['desde'] ?? null, $datos['hasta'] ?? null));
        }

        return response()->json(BitacoraDelNegocio::de(
            (int) $request->attributes->get('busines_id'),
            isset($datos['user_id']) ? (int) $datos['user_id'] : null,
            (int) ($datos['pagina'] ?? 1),
            (int) ($datos['por_pagina'] ?? 30),
            $datos['desde'] ?? null,
            $datos['hasta'] ?? null,
        ));
    }

    /** @return Collection<int, string> id => nombre de las tiendas del dueño */
    private function tiendasDelDueno(Request $request)
    {
        return $this->negocios->negociosDe((int) $request->user()->user_id)
            ->mapWithKeys(fn ($b) => [(int) $b->id => (string) $b->name]);
    }

    /**
     * @param  list<int>  $pedidas
     * @return list<int>
     */
    private function soloSuyas(Request $request, array $pedidas): array
    {
        $suyas = $this->tiendasDelDueno($request)->keys()->all();
        $ajenas = array_diff(array_map('intval', $pedidas), $suyas);

        abort_if($ajenas !== [], 422, 'Solo puedes asignar tus propias tiendas.');

        return array_values(array_map('intval', $pedidas));
    }

    // Un administrador de otro dueño no se toca desde aquí: 404, como si no existiera.
    private function delEquipo(Request $request, int $userId): void
    {
        $es = DB::table('business_memberships')
            ->where('user_id', $userId)->where('role_id', $this->rolAdministrador())
            ->whereIn('business_id', $this->tiendasDelDueno($request)->keys())
            ->exists();

        abort_unless($es, 404, 'Ese administrador no es de tu equipo.');
    }

    /**
     * @param  list<int>  $tiendas
     * @param  list<int>  $delDueno
     */
    private function ponerEn(int $userId, array $tiendas, array $delDueno = []): void
    {
        $rol = $this->rolAdministrador();

        DB::transaction(function () use ($userId, $tiendas, $delDueno, $rol) {
            DB::table('business_memberships')->where('user_id', $userId)->where('role_id', $rol)
                ->whereIn('business_id', array_diff($delDueno, $tiendas))->update(['is_active' => false]);

            foreach ($tiendas as $tienda) {
                DB::table('business_memberships')->updateOrInsert(
                    ['business_id' => $tienda, 'user_id' => $userId, 'role_id' => $rol],
                    ['is_active' => true],
                );
            }

            // Queda como cliente de las tiendas a las que entra, y deja de ser «empleado» en las otras.
            $this->empleados->sincronizar($userId);
        });
    }

    private function rolAdministrador(): int
    {
        return $this->roles->idDelRol('business', 'manager');
    }
}
