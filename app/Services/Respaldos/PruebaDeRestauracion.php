<?php

declare(strict_types=1);

namespace App\Services\Respaldos;

use App\Console\Commands\RespaldoHorario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;
use ZipArchive;

class PruebaDeRestauracion
{
    /** @var list<string> */
    private array $informe = [];

    private int $fallos = 0;

    /** @return array{ok: bool, informe: list<string>} */
    public function correr(?string $archivo = null): array
    {
        $this->informe = [];
        $this->fallos = 0;
        $tmp = storage_path('app/restauracion-prueba/'.now()->format('YmdHis').'-'.Str::random(6));
        File::ensureDirectoryExists($tmp);
        $base = null;
        $inicio = microtime(true);

        try {
            $zip = $archivo ?? $this->descargarLaUltima($tmp);
            $volcado = $this->extraer($zip, $tmp);
            $base = new BaseDesechable;
            $base->crear();
            $base->importar($volcado);
            $this->anotar(sprintf('Descargada y restaurada en la base desechable %s en %d s.', $base->nombre, microtime(true) - $inicio));
            foreach ((new RevisionDeLaCopia)->revisar($base->conexion(), DB::connection(), $base->driver()) as [$bien, $linea]) {
                $bien ? $this->anotar($linea) : $this->fallar($linea);
            }
        } catch (Throwable $e) {
            $this->fallar('La prueba se detuvo: '.$e->getMessage());
        } finally {
            $this->limpiar($base, $tmp);
        }

        return ['ok' => $this->fallos === 0, 'informe' => $this->informe];
    }

    private function descargarLaUltima(string $tmp): string
    {
        $ultima = null;

        foreach ((array) config('backup.backup.destination.disks') as $disco) {
            foreach ([(string) config('backup.backup.name'), RespaldoHorario::nombre()] as $nombre) {
                $copia = BackupDestination::create((string) $disco, $nombre)->newestBackup();

                if ($copia instanceof Backup && ($ultima === null || $copia->date()->gt($ultima->date()))) {
                    $ultima = $copia;
                }
            }
        }

        if ($ultima === null) {
            throw new RuntimeException('No hay ninguna copia en el destino de respaldos.');
        }

        $this->anotar('Copia: '.$ultima->path().' del '.$ultima->date()->timezone('America/Bogota')->format('Y-m-d H:i')
            .' (hora de Colombia), '.round($ultima->sizeInBytes() / 1048576, 1).' MB.');

        $destino = $tmp.DIRECTORY_SEPARATOR.'copia.zip';
        $entrada = $ultima->stream();
        $salida = fopen($destino, 'w');

        if (! is_resource($entrada) || $salida === false) {
            throw new RuntimeException('No se pudo descargar la copia.');
        }

        stream_copy_to_stream($entrada, $salida);
        fclose($salida);

        return $destino;
    }

    private function extraer(string $zip, string $tmp): string
    {
        $archivo = new ZipArchive;

        if ($archivo->open($zip) !== true) {
            throw new RuntimeException('La copia no es un zip legible.');
        }

        $clave = config('backup.backup.password');

        if (is_string($clave) && $clave !== '') {
            $archivo->setPassword($clave);
        }

        for ($i = 0; $i < $archivo->numFiles; $i++) {
            $nombre = (string) $archivo->getNameIndex($i);

            if (str_starts_with($nombre, 'db-dumps/') && ! str_ends_with($nombre, '/')) {
                if (! $archivo->extractTo($tmp, $nombre)) {
                    throw new RuntimeException('No se pudo extraer '.$nombre.' (¿BACKUP_ARCHIVE_PASSWORD distinta?).');
                }

                $archivo->close();

                return $tmp.DIRECTORY_SEPARATOR.$nombre;
            }
        }

        throw new RuntimeException('La copia no trae volcado de la base (carpeta db-dumps).');
    }

    private function limpiar(?BaseDesechable $base, string $tmp): void
    {
        File::deleteDirectory($tmp);

        if ($base === null) {
            return;
        }

        try {
            if ($base->borrar()) {
                $this->anotar("Base desechable {$base->nombre} borrada.");
            }
        } catch (Throwable $e) {
            $this->fallar("No se pudo borrar la base desechable {$base->nombre}: {$e->getMessage()}. Borrarla a mano.");
        }
    }

    private function anotar(string $linea): void
    {
        $this->informe[] = '  bien  '.$linea;
    }

    private function fallar(string $linea): void
    {
        $this->fallos++;
        $this->informe[] = '  MAL   '.$linea;
    }
}
