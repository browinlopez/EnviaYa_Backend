<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Http\Middleware\ClaveProvisional;
use App\Models\User;
use App\Services\Inventario\DuenosDeLaTienda;
use App\Services\NegocioDelUsuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

// Opera a nombre del dueño: lo ajeno se cierra en la ruta y lo que hace queda en la bitácora.
class AdministradorDeLaTienda
{
    // Campos que se guardan en la bitácora: lo que dice qué cambió, nunca claves ni documentos.
    private const CAMPOS = [
        'status', 'state', 'price', 'unit_price', 'amount', 'monto', 'total', 'quantity', 'cantidad',
        'reason', 'motivo', 'note', 'nota', 'notes', 'counted_cash', 'efectivo_contado', 'available', 'active',
    ];

    // Costos y márgenes: con ellos y el precio se saca la ganancia, que es del dueño.
    public const SENSIBLES = [
        'costo', 'unit_cost', 'costo_total', 'costo_promedio', 'costo_actual', 'ultimo_costo', 'avg_cost', 'margen', 'margen_bruto', 'margin',
    ];

    public const ATRIBUTO_ROL = 'negocio_rol';

    public const ATRIBUTO_QUIEN = 'negocio_quien';

    public static function esAdministrador(Request $request): bool
    {
        return $request->attributes->get(self::ATRIBUTO_ROL) === NegocioDelUsuario::ADMINISTRADOR;
    }

    /** Quien de verdad está detrás de la petición, también cuando se atiende como el dueño. */
    public static function quien(Request $request): ?User
    {
        $quien = $request->attributes->get(self::ATRIBUTO_QUIEN);

        return $quien instanceof User ? $quien : $request->user();
    }

    /** Deja la petición a nombre del dueño de la tienda; false si la tienda no tiene dueño activo. */
    public function actuarComoDueno(Request $request, User $administrador, int $negocioId): bool
    {
        $duenoId = DuenosDeLaTienda::de($negocioId)[0] ?? null;
        $dueno = $duenoId ? User::find($duenoId) : null;

        if (! $dueno) {
            return false;
        }

        $request->attributes->set(self::ATRIBUTO_ROL, NegocioDelUsuario::ADMINISTRADOR);
        $request->attributes->set(self::ATRIBUTO_QUIEN, $administrador);
        $request->setUserResolver(fn () => $dueno);
        Auth::setUser($dueno);
        PermisosDelAdministrador::marcarVisto((int) $administrador->getKey(), $negocioId);

        return true;
    }

    // El guard dura más que la petición (pruebas, Octane): el dueño no queda puesto para la siguiente.
    public function restaurar(Request $request): void
    {
        $quien = $request->attributes->get(self::ATRIBUTO_QUIEN);

        if ($quien instanceof User) {
            Auth::setUser($quien);
        }
    }

    /** Quita costos y márgenes de lo que se le responde al administrador. */
    public function recortar(Request $request, Response $respuesta): Response
    {
        if (! self::esAdministrador($request) || ! $respuesta instanceof JsonResponse) {
            return $respuesta;
        }

        $datos = $respuesta->getData(true);

        if (is_array($datos)) {
            $respuesta->setData($this->sinSensibles($datos));
        }

        return $respuesta;
    }

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    private function sinSensibles(array $datos): array
    {
        foreach ($datos as $clave => $valor) {
            if (is_string($clave) && in_array($clave, self::SENSIBLES, true)) {
                unset($datos[$clave]);
            } elseif (is_array($valor)) {
                $datos[$clave] = $this->sinSensibles($valor);
            }
        }

        return $datos;
    }

    private static function porClaveProvisional(Response $respuesta): bool
    {
        return $respuesta->getStatusCode() === 403 && $respuesta instanceof JsonResponse
            && ($respuesta->getData(true)['reason'] ?? null) === ClaveProvisional::RAZON;
    }

    /** Anota en la bitácora lo que cambió el administrador; una lectura no se anota. */
    public function anotar(Request $request, Response $respuesta, int $negocioId): void
    {
        if (! self::esAdministrador($request) || $request->isMethodSafe()) {
            return;
        }
        // Con la clave provisional la app aún no deja operar: lo que carga por detrás no es un intento.
        if (self::porClaveProvisional($respuesta)) {
            return;
        }

        $ruta = $request->route();
        $plantilla = $ruta ? '/'.ltrim($ruta->uri(), '/') : '/'.$request->path();
        // Leer un chat, la lista o cotizar no son acciones que la dueña deba ver en la Bitácora.
        if (BitacoraDelNegocio::esLectura($plantilla, $respuesta->getStatusCode())
            || preg_match('#/chats/\{chat\}/(entregado|leido)$#', $plantilla) === 1) {
            return;
        }
        $detalle = array_filter(
            ($ruta?->parameters() ?? []) + array_intersect_key($request->except(['password']), array_flip(self::CAMPOS)),
            fn ($v) => is_scalar($v) || $v === null,
        );
        $detalle = array_merge($detalle, (array) $request->attributes->get(BitacoraDelNegocio::ATRIBUTO_DETALLE, []));
        // En el Mostrador el precio va por línea: se anota cuántas se cambiaron a mano.
        $aMano = collect((array) $request->input('lineas', []))->filter(fn ($l) => is_array($l) && isset($l['price']))->count();
        if ($aMano > 0) {
            $detalle['precios_a_mano'] = $aMano;
        }

        try {
            DB::table('business_staff_log')->insert([
                'business_id' => $negocioId,
                'user_id' => self::quien($request)?->getKey(),
                'action' => BitacoraDelNegocio::accion($request->method(), $plantilla, $respuesta->getStatusCode()),
                'method' => $request->method(),
                'path' => mb_substr($plantilla, 0, 200),
                'status' => $respuesta->getStatusCode(),
                'detail' => $detalle === [] ? null : json_encode($detalle, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (Throwable $e) {
            // La bitácora no puede tumbar la venta que ya se hizo.
            Log::warning('No se pudo anotar en la bitácora del negocio: '.$e->getMessage());
        }
    }
}
