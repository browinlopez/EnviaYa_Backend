<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config as ConfigDeCopias;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\HealthyBackupWasFound;
use Spatie\Backup\Exceptions\NotificationCouldNotBeSent;
use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatus;

// Una copia que falla en silencio solo se descubre el día que hace falta restaurar.
function recargarLaConfigDeCopias(): void
{
    app()->forgetInstance(ConfigDeCopias::class);
}

function destinoDePrueba(): BackupDestination
{
    Storage::fake('local');

    return BackupDestination::create('local', config('app.name'));
}

it('manda el aviso de que la copia fallo a una direccion que existe', function () {
    Notification::fake();

    event(new BackupHasFailed(new Exception('mysqldump se murio a medias')));

    Notification::assertSentTo(
        app(Notifiable::class),
        BackupHasFailedNotification::class,
        function ($aviso, array $canales) {
            expect($canales)->toContain('mail');

            return true;
        }
    );

    $destinatario = app(Notifiable::class)->routeNotificationForMail();

    expect($destinatario)
        ->toBeString()
        ->not->toContain('example.com')
        ->not->toStartWith('your@')
        ->toMatch('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i');
});

it('no deja ninguna direccion de pega en la configuracion', function () {
    $sospechosas = [];

    foreach (glob(config_path('*.php')) as $archivo) {
        $codigo = '';

        foreach (token_get_all(file_get_contents($archivo)) as $pieza) {
            if (is_array($pieza) && in_array($pieza[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $codigo .= is_array($pieza) ? $pieza[1] : $pieza;
        }

        foreach (['example.com', 'your@', 'changeme'] as $pega) {
            if (str_contains($codigo, $pega)) {
                $sospechosas[] = basename($archivo).' → '.$pega;
            }
        }
    }

    expect($sospechosas)->toBe([]);
});

it('avisa por correo del fallo de la copia y del latido; lo demas lo junta alertas:revisar', function () {
    $canales = config('backup.notifications.notifications');

    expect($canales[BackupHasFailedNotification::class])->toBe(['mail']);
    expect($canales[UnhealthyBackupWasFoundNotification::class])->toBe([]);
    expect($canales[CleanupHasFailedNotification::class])->toBe([]);

    expect($canales[BackupWasSuccessfulNotification::class])->toBe(['mail']);

    expect($canales[HealthyBackupWasFoundNotification::class])->toBe([]);
    expect($canales[CleanupWasSuccessfulNotification::class])->toBe([]);
});

it('desactiva un aviso vaciando sus canales, no borrando su clave', function () {
    Notification::fake();

    $estado = new BackupDestinationStatus(destinoDePrueba(), []);

    event(new HealthyBackupWasFound($estado));

    Notification::assertNothingSent();
});

it('se cae si alguien BORRA la clave de un aviso en vez de vaciarla', function () {
    Notification::fake();

    $sin = config('backup.notifications.notifications');
    unset($sin[HealthyBackupWasFoundNotification::class]);
    config(['backup.notifications.notifications' => $sin]);
    recargarLaConfigDeCopias();

    $estado = new BackupDestinationStatus(destinoDePrueba(), []);

    expect(fn () => event(new HealthyBackupWasFound($estado)))
        ->toThrow(NotificationCouldNotBeSent::class);
});

it('manda el latido cuando la copia sale bien', function () {
    Notification::fake();

    event(new BackupWasSuccessful(destinoDePrueba()));

    Notification::assertSentTo(
        app(Notifiable::class),
        BackupWasSuccessfulNotification::class
    );
});
