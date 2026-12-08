<?php

declare(strict_types=1);

namespace App\Services\Respaldos;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

// La base donde se prueba la copia: nombre con prefijo propio y nunca la que usa la app.
class BaseDesechable
{
    public const CONEXION = 'restauracion_prueba';

    private const SERVIDOR = 'restauracion_prueba_servidor';

    public readonly string $nombre;

    private bool $creada = false;

    /** @var array<string, mixed> */
    private array $viva;

    public function __construct()
    {
        $this->viva = (array) config('database.connections.'.config('database.default'));
        $this->nombre = config('respaldos.prueba.prefijo').now()->format('YmdHis');

        if ($this->nombre === ($this->viva['database'] ?? null) || ! str_starts_with($this->nombre, 'restauracion_')) {
            throw new RuntimeException('El nombre de la base desechable no es seguro: '.$this->nombre);
        }
    }

    public function driver(): string
    {
        return (string) $this->viva['driver'];
    }

    public function crear(): void
    {
        $this->configurar();

        $this->servidor()->statement($this->driver() === 'pgsql'
            ? 'CREATE DATABASE "'.$this->nombre.'"'
            : 'CREATE DATABASE `'.$this->nombre.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->creada = true;
    }

    public function importar(string $volcado): void
    {
        $c = (array) config('database.connections.'.self::CONEXION);
        $bin = rtrim((string) config('respaldos.prueba.binarios'), '/\\');
        $bin = $bin === '' ? '' : $bin.DIRECTORY_SEPARATOR;

        if ($this->driver() === 'pgsql') {
            $comando = $this->esFormatoPropio($volcado)
                ? [$bin.'pg_restore', '--no-owner', '--no-acl', '--exit-on-error', '-d', $this->nombre, $volcado]
                : [$bin.'psql', '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-d', $this->nombre, '-f', $volcado];
            $comando = array_merge($comando, ['-h', (string) $c['host'], '-p', (string) $c['port'], '-U', (string) $c['username']]);
            $resultado = Process::env(['PGPASSWORD' => (string) $c['password'], 'PGSSLMODE' => (string) ($c['sslmode'] ?? 'prefer')])
                ->timeout(3600)
                ->run($comando);
        } else {
            $entrada = fopen($volcado, 'r');
            $resultado = Process::env(['MYSQL_PWD' => (string) $c['password']])
                ->input($entrada === false ? '' : $entrada)
                ->timeout(3600)
                ->run([$bin.'mysql', '--host='.$c['host'], '--port='.$c['port'], '--user='.$c['username'], $this->nombre]);

            if (is_resource($entrada)) {
                fclose($entrada);
            }
        }

        if ($resultado->failed()) {
            throw new RuntimeException('La restauración falló: '.mb_substr(trim($resultado->errorOutput()), 0, 500));
        }
    }

    public function conexion(): Connection
    {
        return DB::connection(self::CONEXION);
    }

    public function borrar(): bool
    {
        if (! $this->creada) {
            return false;
        }

        DB::purge(self::CONEXION);

        $this->servidor()->statement($this->driver() === 'pgsql'
            ? 'DROP DATABASE IF EXISTS "'.$this->nombre.'" WITH (FORCE)'
            : 'DROP DATABASE IF EXISTS `'.$this->nombre.'`');

        DB::purge(self::SERVIDOR);

        return true;
    }

    private function configurar(): void
    {
        $usuario = (string) config('respaldos.prueba.usuario');
        $credenciales = $usuario === '' ? [] : ['username' => $usuario, 'password' => (string) config('respaldos.prueba.clave')];
        $base = array_merge($this->viva, $credenciales, ['database' => $this->nombre]);
        $mantenimiento = $this->driver() === 'pgsql' ? (string) config('respaldos.prueba.base_de_mantenimiento') : '';

        config([
            'database.connections.'.self::CONEXION => $base,
            'database.connections.'.self::SERVIDOR => array_merge($base, ['database' => $mantenimiento]),
        ]);
    }

    private function servidor(): Connection
    {
        return DB::connection(self::SERVIDOR);
    }

    private function esFormatoPropio(string $volcado): bool
    {
        $f = fopen($volcado, 'r');
        $cabecera = $f === false ? '' : (string) fread($f, 5);

        if ($f !== false) {
            fclose($f);
        }

        return $cabecera === 'PGDMP';
    }
}
