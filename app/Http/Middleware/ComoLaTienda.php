<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\NegocioDelUsuario;
use App\Services\Negocios\AdministradorDeLaTienda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Rutas de la app que el administrador usa como la tienda: chats, clientes y productos.
class ComoLaTienda
{
    // Los campos que el panel llena con la cuenta de quien entró y que deben ser la de la tienda.
    private const CAMPOS = ['user_id'];

    public function __construct(private NegocioDelUsuario $negocios, private AdministradorDeLaTienda $tienda) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $negocioId = (int) $request->header('X-Negocio');

        if (! $usuario || $negocioId <= 0
            || $this->negocios->rolEn((int) $usuario->user_id, $negocioId) !== NegocioDelUsuario::ADMINISTRADOR) {
            return $next($request);
        }

        if (! $this->tienda->actuarComoDueno($request, $usuario, $negocioId)) {
            return response()->json(['message' => 'Esta tienda no tiene un dueño activo.'], 403);
        }

        $dueno = (int) $request->user()->user_id;
        foreach (self::CAMPOS as $campo) {
            if ((int) $request->input($campo) === (int) $usuario->user_id) {
                $request->merge([$campo => $dueno]);
            }
        }
        // Sin el local la lista mezclaría los chats de las otras tiendas del dueño.
        $request->merge(['busines_id' => $negocioId]);

        // Como en `negocio`: costos y márgenes son del dueño también en las rutas de la app.
        $respuesta = $this->tienda->recortar($request, $next($request));
        $this->tienda->anotar($request, $respuesta, $negocioId);
        $this->tienda->restaurar($request);

        return $respuesta;
    }
}
