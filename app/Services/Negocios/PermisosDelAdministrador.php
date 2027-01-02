<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Lo que el dueño le deja ver a cada administrador por tienda; las claves son las del menú.
class PermisosDelAdministrador
{
    public const CLAVES = ['pedidos', 'mostrador', 'productos', 'domiciliarios', 'chats', 'plata', 'fiado', 'clientes'];

    // Las secciones de `permissions` en /negocio/me que se esconden con cada clave.
    public const SECCIONES = [
        'pedidos' => ['pedidos'],
        'mostrador' => ['mostrador'],
        'productos' => ['productos', 'inventario'],
        'domiciliarios' => ['domiciliarios', 'torre'],
        'chats' => ['chats'],
        'plata' => ['dia'],
        'fiado' => ['creditos'],
        // Las reseñas viven dentro de Clientes, como en el menú del panel.
        'clientes' => ['clientes', 'resenas'],
    ];

    // Primer tramo de la ruta bajo /v1/negocio y la clave que la abre; lo que no está queda para todos.
    private const RUTAS = [
        'pedidos' => 'pedidos', 'preordenes' => 'pedidos',
        'caja' => 'mostrador', 'ventas-mostrador' => 'mostrador', 'devoluciones' => 'mostrador',
        'productos' => 'productos', 'catalogo' => 'productos', 'inventario' => 'productos',
        'domiciliarios' => 'domiciliarios', 'torre' => 'domiciliarios', 'efectivo' => 'domiciliarios',
        'chats' => 'chats', 'respuestas-rapidas' => 'chats',
        'cierre-del-dia' => 'plata', 'resumen-por-dia' => 'plata', 'entregas-al-dueno' => 'plata', 'cortes' => 'plata',
        'creditos' => 'fiado',
        'clientes' => 'clientes', 'resenas' => 'clientes',
    ];

    // El Mostrador vende de la lista de productos y crea el que no está: también le abren a él.
    private const COMPARTIDAS = [
        'GET productos' => ['productos', 'mostrador'],
        'POST productos/propio' => ['productos', 'mostrador'],
        // La lista de Clientes sale de aquí; sin «Fiado» el controlador quita las cifras.
        'GET creditos' => ['fiado', 'clientes'],
    ];

    private const ATRIBUTO = 'negocio_permisos';

    private const CADA_CUANTO = 300;

    // Vacía cuando la ruta es de todos: la cuenta, el horario, la pausa.
    /** @return list<string> */
    public static function clavesDeLaRuta(string $metodo, string $uri): array
    {
        $resto = preg_replace('#^/?(v1/)?negocio/#', '', $uri, 1, $cambios);
        if (! $cambios || $resto === null) {
            return [];
        }

        $clave = self::RUTAS[explode('/', $resto)[0]] ?? null;

        return self::COMPARTIDAS[strtoupper($metodo).' '.$resto] ?? ($clave === null ? [] : [$clave]);
    }

    /** @return list<string> */
    public static function deLaPeticion(Request $request): array
    {
        if (! AdministradorDeLaTienda::esAdministrador($request)) {
            return self::CLAVES;
        }

        $guardadas = $request->attributes->get(self::ATRIBUTO);
        if (is_array($guardadas)) {
            return $guardadas;
        }

        $negocioId = (int) ($request->attributes->get('busines_id') ?: $request->header('X-Negocio'));
        $permitidas = self::de((int) AdministradorDeLaTienda::quien($request)?->getKey(), $negocioId);
        $request->attributes->set(self::ATRIBUTO, $permitidas);

        return $permitidas;
    }

    public static function tiene(Request $request, string $clave): bool
    {
        return in_array($clave, self::deLaPeticion($request), true);
    }

    /** @return list<string> */
    public static function de(int $userId, int $negocioId): array
    {
        $guardado = self::membresias($userId, [$negocioId])->value('permissions');

        return self::leer($guardado);
    }

    // NULL en la base es todo: así quedan los administradores que ya existían.
    /** @return list<string> */
    public static function leer(mixed $guardado): array
    {
        if ($guardado === null) {
            return self::CLAVES;
        }

        $lista = is_string($guardado) ? json_decode($guardado, true) : $guardado;

        return array_values(array_intersect(self::CLAVES, is_array($lista) ? $lista : []));
    }

    /**
     * @param  list<string>  $claves
     * @return list<string>
     */
    public static function guardar(int $userId, int $negocioId, array $claves): array
    {
        $limpias = array_values(array_intersect(self::CLAVES, $claves));
        self::membresias($userId, [$negocioId])->update(['permissions' => json_encode($limpias)]);

        return $limpias;
    }

    // Una escritura cada cinco minutos y no en cada petición: el panel consulta seguido.
    public static function marcarVisto(int $userId, int $negocioId): void
    {
        if (! Cache::add("negocio:visto:{$userId}:{$negocioId}", true, self::CADA_CUANTO)) {
            return;
        }

        self::membresias($userId, [$negocioId])
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subSeconds(self::CADA_CUANTO)))
            ->update(['last_seen_at' => now()]);
    }

    /** @param  list<int>  $negocios */
    private static function membresias(int $userId, array $negocios): Builder
    {
        return DB::table('business_memberships')
            ->where('user_id', $userId)->whereIn('business_id', $negocios)
            ->where('role_id', app(RolesDelUsuario::class)->idDelRol('business', 'manager'));
    }
}
