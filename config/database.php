<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'pgsql_v3'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        // Base V3 en PostgreSQL: la app entra con el rol de runtime, que no es dueño de nada.
        'pgsql_v3' => [
            'driver' => 'pgsql',
            'host' => env('DB_V3_HOST', '127.0.0.1'),
            'port' => env('DB_V3_PORT', '5434'),
            'database' => env('DB_V3_DATABASE', 'vecipaya_v3'),
            'username' => env('DB_V3_USERNAME', 'vecipaya_app'),
            'password' => env('DB_V3_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'app',
            'sslmode' => env('DB_V3_SSLMODE', 'prefer'),
            // Laravel manda las fechas sin zona y en la hora de la app: la sesión debe leerlas igual.
            'timezone' => 'America/Bogota',
        ],

        // Solo para migrar la V3: el dueño del esquema, separado del runtime (norma §3).
        'pgsql_v3_migrador' => [
            'driver' => 'pgsql',
            'host' => env('DB_V3_HOST', '127.0.0.1'),
            'port' => env('DB_V3_PORT', '5434'),
            'database' => env('DB_V3_DATABASE', 'vecipaya_v3'),
            'username' => env('DB_V3_MIGRATOR_USERNAME', 'vecipaya_migrador'),
            'password' => env('DB_V3_MIGRATOR_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'app',
            'sslmode' => env('DB_V3_SSLMODE', 'prefer'),
            'timezone' => 'UTC',
        ],

        // Solo para el respaldo nocturno: el runtime no lee la auditoría y el migrador puede borrar.
        'pgsql_v3_respaldo' => [
            'driver' => 'pgsql',
            'host' => env('DB_V3_HOST', '127.0.0.1'),
            'port' => env('DB_V3_PORT', '5434'),
            'database' => env('DB_V3_DATABASE', 'vecipaya_v3'),
            'username' => env('DB_V3_BACKUP_USERNAME', 'vecipaya_respaldo'),
            'password' => env('DB_V3_BACKUP_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'app',
            'sslmode' => env('DB_V3_SSLMODE', 'prefer'),
            'dump' => array_filter([
                'dump_binary_path' => env('DB_V3_DUMP_BINARY_PATH'),
                // `migracion` es transitorio y el rol de respaldo no lo ve; formato propio para pg_restore.
                'add_extra_option' => '--schema=app --schema=audit --format=custom',
                'timeout' => 60 * 10,
            ]),
        ],

        // Solo para `v3:migrar-datos`: la copia de MySQL; en UTC para leer los timestamp tal cual.

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    // Clave de las cuentas de prueba de la V3: llega del entorno de quien la corre, nunca del repo.
    'v3_clave_de_prueba' => env('V3_CLAVE_DE_PRUEBA'),

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            /* En la CONEXION y no en `options`: predis lo ignora ahi. Degradar costaba 2 s por peticion. */
            'timeout' => (float) env('REDIS_TIMEOUT', 0.2),
            'read_write_timeout' => (float) env('REDIS_RW_TIMEOUT', 1.0),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            /* Igual que arriba: sin esto cada peticion con Redis caido paga el intento completo. */
            'timeout' => (float) env('REDIS_TIMEOUT', 0.2),
            'read_write_timeout' => (float) env('REDIS_RW_TIMEOUT', 1.0),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Presupuesto de tiempo en base de datos, por peticion
    |--------------------------------------------------------------------------
    |
    | Milisegundos de SUMA de consultas a partir de los cuales la peticion
    | queda anotada en el canal `rendimiento`. No es un limite: no corta
    | nada, solo avisa.
    |
    | 400 ms de base de datos en una peticion es mucho para esta API: la mas
    | pesada que hay es un informe, y el resto son lecturas de pantalla. El
    | numero se afina con lo que aparezca en el log, no antes.
    |
    | Con 0 se apaga, sin tocar codigo.
    |
    */

    'presupuesto_ms' => (float) env('DB_PRESUPUESTO_MS', 400),

];
