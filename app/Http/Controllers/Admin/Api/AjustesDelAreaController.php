<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GuardarAjustesDelAreaRequest;
use App\Services\Ajustes;
use App\Support\CatalogoDeAjustes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * LOS AJUSTES QUE DECIDE UN ÁREA Y NO TECNOLOGÍA
 *
 * `ajustes` sigue siendo de Tecnología, pero ahí también viven reglas de negocio:
 * las metas del mes las fija Gerencia, y el programa de referidos y la comisión
 * del impulsador los maneja Comercial. Cada grupo de acá abre solo sus claves,
 * con el permiso del módulo que las usa (lo pone la ruta).
 */
class AjustesDelAreaController extends Controller
{
    /** grupo => claves del catálogo que ese grupo puede leer y cambiar */
    public const GRUPOS = [
        'metas' => ['metas.pedidos_mes', 'metas.ventas_mes', 'metas.a_tiempo'],
        'referidos' => ['operacion.referidos_activo', 'operacion.referidos_vigencia_dias'],
        'impulsadores' => ['operacion.comision_impulsador', 'comercial.meta_impulsador_mes'],
    ];

    public function ver(Request $request): JsonResponse
    {
        return response()->json(['settings' => $this->ajustesDe((string) $request->route('grupo'))]);
    }

    public function guardar(GuardarAjustesDelAreaRequest $request): JsonResponse
    {
        $grupo = (string) $request->route('grupo');
        $cambios = Ajustes::guardar(Arr::dot($request->validated()), $request->user()?->getKey());

        return response()->json([
            'message' => $cambios === [] ? 'No había nada que cambiar.' : 'Ajustes guardados.',
            'changes' => $cambios,
            'settings' => $this->ajustesDe($grupo),
        ]);
    }

    /** @return list<array<string, mixed>> en la misma forma que la pantalla de Ajustes */
    private function ajustesDe(string $grupo): array
    {
        $valores = Ajustes::todos();

        return array_map(function (string $clave) use ($valores) {
            $def = CatalogoDeAjustes::definicion($clave) ?? [];

            return [
                'key' => $clave, 'label' => $def['etiqueta'] ?? $clave, 'type' => $def['tipo'] ?? 'texto',
                'help' => $def['ayuda'] ?? null, 'suffix' => $def['sufijo'] ?? null,
                'value' => $valores[$clave] ?? null, 'default' => $def['defecto'] ?? null,
            ];
        }, self::GRUPOS[$grupo] ?? []);
    }
}
