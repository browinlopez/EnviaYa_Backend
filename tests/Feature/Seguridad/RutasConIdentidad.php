<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Rutas;
use ReflectionClass;
use ReflectionMethod;

// Qué rutas leen un identificador de quien pide y quién se lo pone: la sesión o la lista de ajenos.
final class RutasConIdentidad
{
    public const CAMPOS = ['user_id', 'buyer_id', 'domiciliary_id', 'busines_id', 'business_id'];

    private const DE_NEGOCIO = ['busines_id', 'business_id'];

    /** @return array<string, array{ruta: Route, campos: list<string>}> */
    public static function todas(): array
    {
        $halladas = [];

        foreach (Rutas::getRoutes() as $ruta) {
            if (self::esDelEquipo($ruta)) {
                continue;
            }

            $campos = self::camposQueLee($ruta);

            if ($campos !== []) {
                $halladas[self::clave($ruta)] = ['ruta' => $ruta, 'campos' => $campos];
            }
        }

        ksort($halladas);

        return $halladas;
    }

    public static function clave(Route $ruta): string
    {
        $metodos = array_values(array_diff($ruta->methods(), ['HEAD']));

        return implode('|', $metodos).' '.$ruta->uri();
    }

    // `pisar`: la puerta `negocio` reemplaza lo que mande el cliente por el negocio de la sesión.
    /** @return array{fuente: string, modo: string}|null */
    public static function cobertura(Route $ruta, string $campo): ?array
    {
        foreach ($ruta->gatherMiddleware() as $mw) {
            if (! is_string($mw)) {
                continue;
            }

            if ($mw === 'negocio' && in_array($campo, self::DE_NEGOCIO, true)) {
                return ['fuente' => 'negocio', 'modo' => 'pisar'];
            }

            if (str_starts_with($mw, 'sesion:')) {
                $partes = explode(',', substr($mw, strlen('sesion:')));

                if (in_array($campo, array_slice($partes, 2), true)) {
                    return ['fuente' => $partes[0], 'modo' => $partes[1] ?? ''];
                }
            }
        }

        return null;
    }

    private static function esDelEquipo(Route $ruta): bool
    {
        $mws = array_filter($ruta->gatherMiddleware(), 'is_string');

        return str_starts_with($ruta->uri(), 'v1/admin') || in_array('admin', $mws, true);
    }

    /** @return list<string> */
    private static function camposQueLee(Route $ruta): array
    {
        $accion = $ruta->getActionName();

        if (! str_contains($accion, '@')) {
            return [];
        }

        [$clase, $metodo] = explode('@', $accion);

        if (! class_exists($clase) || ! method_exists($clase, $metodo)) {
            return [];
        }

        $reflejo = new ReflectionMethod($clase, $metodo);
        $fuentes = [self::cuerpoDe($reflejo)];

        foreach ($reflejo->getParameters() as $p) {
            $tipo = $p->getType();
            $nombre = $tipo instanceof \ReflectionNamedType ? $tipo->getName() : null;

            if ($nombre && ! $tipo->isBuiltin() && is_subclass_of($nombre, FormRequest::class)) {
                $fuentes[] = self::reglasDe($nombre);
            }
        }

        $campos = [];

        foreach (self::CAMPOS as $campo) {
            foreach ($fuentes as $i => $codigo) {
                $patron = $i === 0 ? self::lectura($campo) : '/[\'"]'.$campo.'[\'"]\s*=>/';

                if (preg_match($patron, $codigo)) {
                    $campos[] = $campo;
                    break;
                }
            }
        }

        $campos = array_merge($campos, array_values(array_filter(
            self::CAMPOS,
            fn ($c) => in_array($c, $ruta->parameterNames(), true) && ! in_array($c, $campos, true),
        )));

        return $campos;
    }

    private static function cuerpoDe(ReflectionMethod $m): string
    {
        $lineas = file((string) $m->getFileName());

        return implode('', array_slice($lineas, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }

    /** @param class-string $clase */
    private static function reglasDe(string $clase): string
    {
        return (string) file_get_contents((string) (new ReflectionClass($clase))->getFileName());
    }

    // Leer el campo del cliente: input(), ->campo, ['campo'] validado o una regla en línea.
    private static function lectura(string $c): string
    {
        $q = '[\'"]'.$c.'[\'"]';

        return '/\$request->(input|query|get|integer|string|post|filled|has|validated|boolean|json|missing|exists)\(\s*'.$q
            .'|\$request->'.$c.'\b|\$request\['.$q
            .'|\$(validated|datos|data|v|valid|input|payload|validos)\['.$q.'\]'
            .'|'.$q.'\s*=>\s*\[?\s*[\'"](required|nullable|sometimes|integer|exists|numeric|bail|filled)/';
    }
}
