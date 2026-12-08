<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\NegocioDelUsuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Uso: `sesion:{cuenta|ficha|negocio},{rechazar|invitado|ajeno},campo[,campo…]`.
class IdentidadDeLaSesion
{
    public const RECHAZAR = 'rechazar';

    public const INVITADO = 'invitado';

    public const AJENO = 'ajeno';

    // Rol 4 es el equipo interno; su alcance lo decide `EnsureAdmin`.
    private const ROL_EQUIPO = 4;

    private const MENSAJES = [
        'cuenta' => 'Esa cuenta no es tuya.',
        'ficha' => 'Esa ficha de domiciliario no es tuya.',
        'negocio' => 'Ese negocio no es tuyo.',
    ];

    public function handle(Request $request, Closure $next, string $fuente, string $modo, string ...$campos): Response
    {
        $usuario = $request->user();

        if ($fuente === 'negocio' && $usuario && $this->cabeceraAjena($request, $usuario)) {
            return response()->json(['message' => self::MENSAJES['negocio']], 403);
        }

        $propio = $usuario ? $this->propio($request, $usuario, $fuente) : null;

        foreach ($campos as $campo) {
            $pedido = $request->input($campo);

            if ($pedido === null || $pedido === '') {
                // Las versiones nuevas de la app ya no lo mandan: se completa con el de la sesión.
                if ($propio !== null) {
                    $request->merge([$campo => $propio]);
                }

                continue;
            }

            if ($modo === self::AJENO || $this->esSuyo($usuario, $fuente, $pedido)) {
                continue;
            }

            if ($modo === self::INVITADO) {
                $this->quitar($request, $campo);

                continue;
            }

            return response()->json(['message' => self::MENSAJES[$fuente] ?? 'No es tuyo.'], 403);
        }

        return $next($request);
    }

    private function propio(Request $request, User $usuario, string $fuente): ?int
    {
        return match ($fuente) {
            'cuenta' => (int) $usuario->user_id,
            'ficha' => $this->fichaDe($usuario),
            'negocio' => $this->negocioActivo($request, $usuario),
            default => null,
        };
    }

    private function fichaDe(User $usuario): ?int
    {
        $id = $usuario->domiciliary()->first()?->domiciliary_id;

        return $id ? (int) $id : null;
    }

    // El mismo criterio que la puerta `negocio`: el de `X-Negocio` o, sin cabecera, el primero.
    private function negocioActivo(Request $request, User $usuario): ?int
    {
        $pedido = $request->header('X-Negocio');

        if ($pedido !== null && $pedido !== '') {
            return app(NegocioDelUsuario::class)->administra((int) $usuario->user_id, (int) $pedido) ? (int) $pedido : null;
        }

        $primero = app(NegocioDelUsuario::class)->negociosDe((int) $usuario->user_id)->first();

        return $primero ? (int) $primero->busines_id : null;
    }

    private function cabeceraAjena(Request $request, User $usuario): bool
    {
        $pedido = $request->header('X-Negocio');

        return $pedido !== null && $pedido !== '' && ! $this->esSuyo($usuario, 'negocio', $pedido);
    }

    private function esSuyo(?User $usuario, string $fuente, mixed $pedido): bool
    {
        if (! $usuario || ! is_numeric($pedido)) {
            return false;
        }

        if ((int) $usuario->rol === self::ROL_EQUIPO) {
            return true;
        }

        return match ($fuente) {
            'cuenta' => (int) $pedido === (int) $usuario->user_id,
            'ficha' => (int) $pedido === $this->fichaDe($usuario),
            'negocio' => app(NegocioDelUsuario::class)->administra((int) $usuario->user_id, (int) $pedido),
            default => false,
        };
    }

    private function quitar(Request $request, string $campo): void
    {
        $request->query->remove($campo);
        $request->request->remove($campo);

        if ($request->isJson()) {
            $request->json()->remove($campo);
        }
    }
}
