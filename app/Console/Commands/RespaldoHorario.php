<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Alertas\Latido;
use App\Support\DestinoDelRespaldo;
use Illuminate\Console\Command;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Tasks\Backup\BackupJobFactory;
use Throwable;

class RespaldoHorario extends Command
{
    protected $signature = 'respaldos:horario';

    protected $description = 'Copia solo la base de datos a la carpeta horaria del destino de respaldos';

    public function handle(): int
    {
        $nombre = self::nombre();
        $datos = config('backup');
        $datos['backup']['name'] = $nombre;

        try {
            DestinoDelRespaldo::comprobar();

            // Sin avisos de spatie: cada hora un «copia correcta» sería ruido; los fallos van a las alertas.
            BackupJobFactory::createFromConfig(Config::fromArray($datos))
                ->dontBackupFilesystem()
                ->disableNotifications()
                ->disableSignals()
                ->run();

            $borradas = self::podar($nombre);
            Latido::marcar('respaldo-horario');
            $this->info("  Copia horaria hecha en «{$nombre}»; {$borradas} copia(s) vieja(s) retirada(s).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            Latido::fallo('respaldo-horario', $e->getMessage());
            report($e);
            $this->error('  La copia horaria falló: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    // Carpeta aparte: la limpieza diaria de spatie no puede borrar ni confundir las copias completas.
    public static function nombre(): string
    {
        return config('backup.backup.name').'-horario';
    }

    public static function podar(string $nombre): int
    {
        $corte = now()->subHours((int) config('respaldos.horario.conservar_horas'));
        $borradas = 0;

        foreach ((array) config('backup.backup.destination.disks') as $disco) {
            $copias = BackupDestination::create((string) $disco, $nombre)->backups();
            $copias->shift();

            foreach ($copias as $copia) {
                if ($copia->date()->lt($corte)) {
                    $copia->delete();
                    $borradas++;
                }
            }
        }

        return $borradas;
    }
}
