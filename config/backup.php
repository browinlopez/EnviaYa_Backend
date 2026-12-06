<?php

use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Cleanup\Strategies\DefaultStrategy;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes;

/*
|--------------------------------------------------------------------------
| COPIAS DE SEGURIDAD
|--------------------------------------------------------------------------
|
| Un respaldo que nunca se restauró no es un respaldo: es una carpeta. De ahí
| que además del comando de copia esté programada una VERIFICACIÓN — si la
| última copia falta o pesa cero, alguien se enterará el mismo día en vez de
| el día que haga falta restaurarla.
|
| Va al MISMO destino que el resto de archivos (R2) y no al disco local: una
| copia en el mismo servidor que la base no protege del caso que importa, que
| es perder el servidor.
|
*/

return [

    'backup' => [
        /*
         * The name of this application. You can use this name to monitor
         * the backups.
         */
        'name' => env('APP_NAME', 'laravel-backup'),

        'source' => [
            'files' => [
                /*
                 * The list of directories and files that will be included in the backup.
                 */
                'include' => [
                    base_path(),
                ],

                /*
                 * These directories and files will be excluded from the backup.
                 *
                 * Directories used by the backup process will automatically be excluded.
                 */
                'exclude' => [
                    base_path('vendor'),
                    base_path('node_modules'),
                ],

                /*
                 * Determines if symlinks should be followed.
                 */
                'follow_links' => false,

                /*
                 * Determines if it should avoid unreadable folders.
                 */
                'ignore_unreadable_directories' => false,

                /*
                 * This path is used to make directories in resulting zip-file relative
                 * Set to `null` to include complete absolute path
                 * Example: base_path()
                 */
                'relative_path' => null,
            ],

            /*
             * The names of the connections to the databases that should be backed up
             * MySQL, PostgreSQL, SQLite and Mongo databases are supported.
             *
             * The content of the database dump may be customized for each connection
             * by adding a 'dump' key to the connection settings in config/database.php.
             * E.g.
             * 'mysql' => [
             *       ...
             *      'dump' => [
             *           'exclude_tables' => [
             *                'table_to_exclude_from_backup',
             *                'another_table_to_exclude'
             *            ]
             *       ],
             * ],
             *
             * If you are using only InnoDB tables on a MySQL server, you can
             * also supply the useSingleTransaction option to avoid table locking.
             *
             * E.g.
             * 'mysql' => [
             *       ...
             *      'dump' => [
             *           'useSingleTransaction' => true,
             *       ],
             * ],
             *
             * For a complete list of available customization options, see https://github.com/spatie/db-dumper
             */
            'databases' => [
                // Con la V3 copia un rol de solo lectura: el de runtime no puede leer todas las tablas.
                env('DB_CONNECTION', 'mysql') === 'pgsql_v3' ? 'pgsql_v3_respaldo' : env('DB_CONNECTION', 'mysql'),
            ],
        ],

        /*
         * The database dump can be compressed to decrease disk space usage.
         *
         * Out of the box Laravel-backup supplies
         * Spatie\DbDumper\Compressors\GzipCompressor::class.
         *
         * You can also create custom compressor. More info on that here:
         * https://github.com/spatie/db-dumper#using-compression
         *
         * If you do not want any compressor at all, set it to null.
         */
        'database_dump_compressor' => null,

        /*
         * If specified, the database dumped file name will contain a timestamp (e.g.: 'Y-m-d-H-i-s').
         */
        'database_dump_file_timestamp_format' => null,

        /*
         * The base of the dump filename, either 'database' or 'connection'
         *
         * If 'database' (default), the dumped filename will contain the database name.
         * If 'connection', the dumped filename will contain the connection name.
         */
        'database_dump_filename_base' => 'database',

        /*
         * The file extension used for the database dump files.
         *
         * If not specified, the file extension will be .archive for MongoDB and .sql for all other databases
         * The file extension should be specified without a leading .
         */
        // El volcado de la V3 va en formato propio de pg_dump: se restaura con pg_restore, no con psql.
        'database_dump_file_extension' => env('DB_CONNECTION') === 'pgsql_v3' ? 'dump' : '',

        'destination' => [
            /*
             * The compression algorithm to be used for creating the zip archive.
             *
             * If backing up only database, you may choose gzip compression for db dump and no compression at zip.
             *
             * Some common algorithms are listed below:
             * ZipArchive::CM_STORE (no compression at all; set 0 as compression level)
             * ZipArchive::CM_DEFAULT
             * ZipArchive::CM_DEFLATE
             * ZipArchive::CM_BZIP2
             * ZipArchive::CM_XZ
             *
             * For more check https://www.php.net/manual/zip.constants.php and confirm it's supported by your system.
             */
            'compression_method' => ZipArchive::CM_DEFAULT,

            /*
             * The compression level corresponding to the used algorithm; an integer between 0 and 9.
             *
             * Check supported levels for the chosen algorithm, usually 1 means the fastest and weakest compression,
             * while 9 the slowest and strongest one.
             *
             * Setting of 0 for some algorithms may switch to the strongest compression.
             */
            'compression_level' => 9,

            /*
             * The filename prefix used for the backup zip file.
             */
            'filename_prefix' => '',

            /*
             * The disk names on which the backups will be stored.
             */
            'disks' => [
                /*
                 * R2 si está configurado; si no, local. Una copia en el mismo
                 * servidor que la base no protege del caso que importa —perder
                 * el servidor— pero es mejor que ninguna, y no obliga a tener
                 * el almacenamiento listo para que esto funcione.
                 */
                env('BACKUP_DISK', 'local'),
            ],
        ],

        /*
         * The directory where the temporary files will be stored.
         */
        'temporary_directory' => storage_path('app/backup-temp'),

        /*
         * The password to be used for archive encryption.
         * Set to `null` to disable encryption.
         */
        'password' => env('BACKUP_ARCHIVE_PASSWORD'),

        /*
         * The encryption algorithm to be used for archive encryption.
         * You can set it to `null` or `false` to disable encryption.
         *
         * When set to 'default', we'll use ZipArchive::EM_AES_256 if it is
         * available on your system.
         */
        'encryption' => 'default',

        /*
         * The number of attempts, in case the backup command encounters an exception
         */
        'tries' => 1,

        /*
         * The number of seconds to wait before attempting a new backup if the previous try failed
         * Set to `0` for none
         */
        'retry_delay' => 0,
    ],

    /*
     * You can get notified when specific events occur. Out of the box you can use 'mail' and 'slack'.
     * For Slack you need to install laravel/slack-notification-channel.
     *
     * You can also use your own notification classes, just make sure the class is named after one of
     * the `Spatie\Backup\Notifications\Notifications` classes.
     */
    'notifications' => [
        /*
         * CUIDADO AL DESACTIVAR UNO DE ESTOS: la clave se queda, la lista de
         * canales se vacía.
         *
         * `Notifications\EventHandler::subscribe()` se suscribe a los SEIS
         * eventos pase lo que pase, y `determineNotification()` lanza
         * `NotificationCouldNotBeSent` cuando el evento no encuentra su clase
         * aquí. O sea que BORRAR una línea no silencia el aviso: tumba el
         * comando que lo emite. `backup:monitor` con una copia sana se caería.
         * Con `=> []`, `BaseNotification::via()` devuelve un array vacío y
         * Laravel no manda nada, que es lo que se quería.
         */
        'notifications' => [
            // Los cuatro que importan: algo salió mal, o lleva más de un día
            // sin copia.
            BackupHasFailedNotification::class => ['mail'],
            UnhealthyBackupWasFoundNotification::class => ['mail'],
            CleanupHasFailedNotification::class => ['mail'],

            /*
             * Este se queda a propósito, y es el único «todo bien» que se
             * manda: es el latido. Si el cron entero muere, ningún aviso
             * puede salir de dentro de la aplicación —no hay nada que lo
             * dispare— y la única señal posible es que alguien eche en falta
             * el correo de cada mañana.
             */
            BackupWasSuccessfulNotification::class => ['mail'],

            // Redundantes con el latido de arriba: dos correos diarios más
            // que dicen que no pasa nada. Tres «todo bien» al día es la
            // forma más rápida de que nadie lea el cuarto, que es el que
            // avisa del fallo.
            HealthyBackupWasFoundNotification::class => [],
            CleanupWasSuccessfulNotification::class => [],
        ],

        /*
         * Here you can specify the notifiable to which the notifications should be sent. The default
         * notifiable will use the variables specified in this config file.
         */
        'notifiable' => Notifiable::class,

        'mail' => [
            /*
             * ESTO ERA `your@example.com`, el valor que trae el paquete.
             *
             * No es que no llegara el aviso: es que el aviso de que la copia
             * de seguridad FALLÓ se mandaba a una dirección que no existe,
             * desde `gerencia@vecipaya.com`. Dos consecuencias, y la segunda
             * es peor que la primera: nadie se entera de que no hay copia, y
             * cada fallo genera un rebote contra el propio dominio, que es de
             * donde salen los correos de los pedidos.
             *
             * Comprobado con la aplicación en marcha, no leyendo este archivo:
             * `app(Notifiable::class)->routeNotificationForMail()` devolvía
             * `your@example.com`.
             */
            /*
             * `?:` Y NO EL SEGUNDO ARGUMENTO DE `env()`, y es la
             * diferencia entre arrancar y no arrancar. El defecto de
             * `env()` solo entra cuando la clave NO ESTA; con
             * `BACKUP_MAIL_TO=` vacia —como viene en `.env.example`—
             * llega una cadena vacía, Spatie la valida como correo y
             * lanza `InvalidConfig` antes de que arranque nada. Tumbó
             * el CI entero el 16 de noviembre de 2026.
             */
            'to' => env('BACKUP_MAIL_TO') ?: 'gerencia@vecipaya.com',

            /*
             * El REMITENTE tambien venia del esqueleto, y lo encontro la
             * prueba, no yo: `config/mail.php` ya estaba arreglado y este
             * bloque es OTRO, propio del paquete. Con el `.env` sin
             * `MAIL_FROM_ADDRESS`, el aviso de que no hay copia saldria de
             * `hello@example.com` hacia una direccion de verdad, y un SMTP
             * serio lo rechaza por remitente ajeno al dominio autenticado:
             * el aviso seguiria sin llegar, con el destinatario ya corregido.
             */
            'from' => [
                'address' => env('MAIL_FROM_ADDRESS', 'gerencia@vecipaya.com'),
                'name' => env('MAIL_FROM_NAME', "VeciPa'Ya"),
            ],
        ],

        'slack' => [
            'webhook_url' => '',

            /*
             * If this is set to null the default channel of the webhook will be used.
             */
            'channel' => null,

            'username' => null,

            'icon' => null,
        ],

        'discord' => [
            'webhook_url' => '',

            /*
             * If this is an empty string, the name field on the webhook will be used.
             */
            'username' => '',

            /*
             * If this is an empty string, the avatar on the webhook will be used.
             */
            'avatar_url' => '',
        ],
    ],

    /*
     * Here you can specify which backups should be monitored.
     * If a backup does not meet the specified requirements the
     * UnHealthyBackupWasFound event will be fired.
     */
    'monitor_backups' => [
        [
            'name' => env('APP_NAME', 'laravel-backup'),
            // El MISMO disco al que se copia: vigilar `local` mientras la copia
            // va a R2 daría siempre "no hay respaldos" — o peor, "todo bien"
            // sobre un disco vacío.
            'disks' => [env('BACKUP_DISK', 'local')],
            'health_checks' => [
                MaximumAgeInDays::class => 1,
                MaximumStorageInMegabytes::class => 5000,
            ],
        ],

        /*
        [
            'name' => 'name of the second app',
            'disks' => ['local', 's3'],
            'health_checks' => [
                \Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays::class => 1,
                \Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes::class => 5000,
            ],
        ],
        */
    ],

    'cleanup' => [
        /*
         * The strategy that will be used to cleanup old backups. The default strategy
         * will keep all backups for a certain amount of days. After that period only
         * a daily backup will be kept. After that period only weekly backups will
         * be kept and so on.
         *
         * No matter how you configure it the default strategy will never
         * delete the newest backup.
         */
        'strategy' => DefaultStrategy::class,

        'default_strategy' => [
            /*
             * The number of days for which backups must be kept.
             */
            'keep_all_backups_for_days' => 7,

            /*
             * After the "keep_all_backups_for_days" period is over, the most recent backup
             * of that day will be kept. Older backups within the same day will be removed.
             * If you create backups only once a day, no backups will be removed yet.
             */
            'keep_daily_backups_for_days' => 16,

            /*
             * After the "keep_daily_backups_for_days" period is over, the most recent backup
             * of that week will be kept. Older backups within the same week will be removed.
             * If you create backups only once a week, no backups will be removed yet.
             */
            'keep_weekly_backups_for_weeks' => 8,

            /*
             * After the "keep_weekly_backups_for_weeks" period is over, the most recent backup
             * of that month will be kept. Older backups within the same month will be removed.
             */
            'keep_monthly_backups_for_months' => 4,

            /*
             * After the "keep_monthly_backups_for_months" period is over, the most recent backup
             * of that year will be kept. Older backups within the same year will be removed.
             */
            'keep_yearly_backups_for_years' => 2,

            /*
             * After cleaning up the backups remove the oldest backup until
             * this amount of megabytes has been reached.
             * Set null for unlimited size.
             */
            'delete_oldest_backups_when_using_more_megabytes_than' => 5000,
        ],

        /*
         * The number of attempts, in case the cleanup command encounters an exception
         */
        'tries' => 1,

        /*
         * The number of seconds to wait before attempting a new cleanup if the previous try failed
         * Set to `0` for none
         */
        'retry_delay' => 0,
    ],

];
