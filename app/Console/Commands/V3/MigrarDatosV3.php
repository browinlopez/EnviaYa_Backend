<?php

declare(strict_types=1);

namespace App\Console\Commands\V3;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\FuenteMysql;
use App\Services\MigracionV3\MigradorV3;
use App\Services\MigracionV3\Pasos\Paso;
use App\Services\MigracionV3\Validacion;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// docs/bd-v3/MIGRACION-DE-DATOS.md: de la copia de MySQL a una V3 vacía, con el dueño del esquema.
class MigrarDatosV3 extends Command
{
    protected $signature = 'v3:migrar-datos
        {--validar : Solo compara origen y destino (no escribe en app)}
        {--solo=* : Corre solo estos pasos}
        {--informe= : Archivo del informe de validación, fuera del repositorio}
        {--zona=America/Bogota : Zona de la hora de pared que guardaba MySQL}';

    protected $description = 'Pasa los datos de MySQL a la V3 en PostgreSQL (pasos ordenados e idempotentes) o los valida';

    private const DESTINO = 'pgsql_v3_migrador';

    public function handle(): int
    {
        $base = (string) DB::connection(self::DESTINO)->getDatabaseName();
        $c = new Contexto(new FuenteMysql, self::DESTINO, CarbonImmutable::now('UTC'), (string) $this->option('zona'));

        if ($this->option('validar')) {
            return $this->validar($c, $base);
        }

        if (! $this->destinoSeguro($c, $base)) {
            return self::FAILURE;
        }

        $solo = $this->option('solo') ?: null;
        $nombres = array_map(fn (Paso $p) => $p->nombre(), MigradorV3::pasos());
        if ($solo !== null && array_diff($solo, $nombres) !== []) {
            $this->error('Pasos que no existen: '.implode(', ', array_diff($solo, $nombres)).'. Son: '.implode(', ', $nombres));

            return self::FAILURE;
        }

        $this->info("Migrando MySQL → {$base}");
        $inicio = microtime(true);
        (new MigradorV3)->correr($c, $solo, fn (string $paso, string $que) => $this->line(sprintf('  %-18s %s', $paso, $que)));
        $this->info(sprintf('Listo en %.1f s. Ahora: php artisan v3:migrar-datos --validar', microtime(true) - $inicio));

        return self::SUCCESS;
    }

    // Nunca sobre una base con datos propios: solo una vacía o una que esta misma migración empezó.
    private function destinoSeguro(Contexto $c, string $base): bool
    {
        if (str_ends_with($base, '_test')) {
            $this->error("{$base} es la base de pruebas: la migración de datos no escribe ahí.");

            return false;
        }

        $empezada = $c->db()->table('migracion.steps')->exists();
        if (! $empezada && $c->db()->table('users')->exists()) {
            $this->error("{$base} ya tiene usuarios y no la empezó esta migración: usa una base V3 recién aprovisionada.");

            return false;
        }

        return true;
    }

    private function validar(Contexto $c, string $base): int
    {
        $lineas = (new Validacion($c))->informe();
        foreach ($lineas as $l) {
            $this->line($l);
        }

        $ruta = (string) ($this->option('informe') ?: sys_get_temp_dir().DIRECTORY_SEPARATOR.'migracion-v3-'.$base.'-'.date('Ymd-His').'.txt');
        if (str_starts_with(realpath(dirname($ruta)) ?: '', base_path())) {
            $this->error('El informe va fuera del repositorio.');

            return self::FAILURE;
        }
        file_put_contents($ruta, implode(PHP_EOL, $lineas).PHP_EOL);
        $this->info("Informe: {$ruta}");

        return self::SUCCESS;
    }
}
