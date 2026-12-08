<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use Closure;

/** Corre los pasos en orden de dependencias; uno ya terminado no se repite (idempotente). */
final class MigradorV3
{
    /** @return list<Pasos\Paso> */
    public static function pasos(): array
    {
        return [
            new Pasos\TablasSinMigrar,
            new Pasos\ReservaDeIds,
            new Pasos\Catalogos,
            new Pasos\Identidad,
            new Pasos\Negocios,
            new Pasos\Catalogo,
            new Pasos\Modulos,
            new Pasos\Apertura,
            new Pasos\Preparacion,
            new Pasos\Pedidos,
            new Pasos\Mostrador,
            new Pasos\Fiado,
            new Pasos\Cortes,
            new Pasos\Logistica,
            new Pasos\Comunicacion,
            new Pasos\Finanzas,
            new Pasos\Cierre,
        ];
    }

    /**
     * @param  list<string>|null  $solo  nombres de pasos; null corre todos
     * @param  Closure(string, string): void  $avisar
     * @return array<string, array{filas: int, segundos: float, saltado: bool}>
     */
    public function correr(Contexto $c, ?array $solo, Closure $avisar): array
    {
        $resumen = [];

        foreach (self::pasos() as $paso) {
            $nombre = $paso->nombre();

            if ($solo !== null && ! in_array($nombre, $solo, true)) {
                continue;
            }

            if ($this->terminado($c, $nombre)) {
                $avisar($nombre, 'ya estaba hecho');
                $resumen[$nombre] = ['filas' => 0, 'segundos' => 0.0, 'saltado' => true];

                continue;
            }

            $inicio = microtime(true);
            $c->paso = $nombre;
            $filas = $c->db()->transaction(function () use ($c, $paso, $nombre) {
                $c->db()->table('migracion.steps')->where('name', $nombre)->delete();
                $c->db()->table('migracion.findings')->where('step', $nombre)->delete();
                $c->db()->table('migracion.steps')->insert(['name' => $nombre]);
                $filas = $paso->ejecutar($c);
                $c->db()->table('migracion.steps')->where('name', $nombre)
                    ->update(['finished_at' => $c->db()->raw('clock_timestamp()'), 'row_count' => $filas]);

                return $filas;
            });
            $segundos = round(microtime(true) - $inicio, 1);
            $avisar($nombre, "{$filas} filas en {$segundos} s");
            $resumen[$nombre] = ['filas' => $filas, 'segundos' => $segundos, 'saltado' => false];
        }

        return $resumen;
    }

    private function terminado(Contexto $c, string $nombre): bool
    {
        return $c->db()->table('migracion.steps')->where('name', $nombre)->whereNotNull('finished_at')->exists();
    }
}
