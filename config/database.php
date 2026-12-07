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

    'default' => env('DB_CONNECTION', 'mysql'),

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

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            /*
             * Dónde está `mysqldump`, que es lo que usa la copia de seguridad.
             *
             * En Linux suele estar en el PATH y no hace falta; en Windows casi
             * nunca lo está, y el error que da —"no se reconoce como un
             * comando"— no menciona la copia de seguridad en ningún momento.
             * Se deja configurable para que el mismo repositorio sirva en las
             * dos partes.
             */
            'dump' => array_filter([
                'dump_binary_path' => env('DB_DUMP_BINARY_PATH'),
                // Sin bloquear las tablas: en producción, un dump con LOCK
                // TABLES deja la aplicación esperando mientras copia.
                'use_single_transaction' => true,
                'timeout' => 60 * 10,
            ]),

            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,

            /*
            |------------------------------------------------------------------
            | LA HORA DE LA CONEXIÓN
            |------------------------------------------------------------------
            |
            | Sin esto la sesión usa la zona del SERVIDOR (`SYSTEM`), mientras
            | PHP trabaja en `America/Bogota`. Mientras las dos coincidan no se
            | nota; en cuanto no coinciden —un VPS Linux está en UTC salvo que
            | alguien lo cambie— aparecen dos relojes en la misma columna:
            |
            |   · lo que escribe Eloquent va en hora de Bogotá;
            |   · lo que rellena la base con `DEFAULT CURRENT_TIMESTAMP` va en
            |     hora del servidor.
            |
            | Dos filas creadas en el mismo instante quedarían con cinco horas
            | de diferencia, y `NOW()` en una consulta tampoco diría lo mismo
            | que `now()` en PHP.
            |
            | NO HACE FALTA PARA QUE LAS FECHAS SEAN CORRECTAS. Las columnas
            | `created_at` / `updated_at` las escribe SIEMPRE la aplicación, con
            | el reloj de PHP; no hay `DEFAULT CURRENT_TIMESTAMP` en ninguna
            | precisamente para no depender del servidor. Esto es para lo demás:
            | un `NOW()` en una consulta cruda, un `CURDATE()`, una comparación
            | de fechas hecha por la base.
            |
            | VIENE VACÍO A PROPÓSITO, y esto importa antes de ponerlo:
            |
            | MySQL guarda los `timestamp` en UTC y los convierte a la zona de
            | la sesión al leerlos. Si hasta ahora la sesión era UTC y se pasa a
            | `-05:00`, TODO lo ya guardado se lee cinco horas corrido. En una
            | base donde el servidor ya está en hora de Colombia no cambia nada;
            | en una donde está en UTC, mueve el pasado.
            |
            | Así que primero se mira, y después se pone:
            |
            |     php artisan db:zona-horaria
            |
            | Ese comando dice si las dos horas coinciden y si es seguro. El
            | valor es `-05:00` y no `America/Bogota`: el offset fijo no exige
            | que el servidor tenga cargadas las tablas de zonas horarias, y
            | Colombia no cambia de hora en verano.
            */
            /*
             * `?: null` Y NO `env('DB_TIMEZONE')` A SECAS.
             *
             * `.env.example` trae `DB_TIMEZONE=` vacia, y vacia NO es lo
             * mismo que ausente: ausente da `null` y Laravel omite la zona;
             * vacia da `''` y se la pasa a MySQL, que contesta
             * `Unknown or incorrect time zone: ''` y tumba la PRIMERA
             * consulta. En el CI eso es el paso de migrar, o sea todo.
             *
             * Y al desplegar seria lo mismo: las migraciones corren contra
             * la base de produccion.
             */
            'timezone' => env('DB_TIMEZONE') ?: null,

            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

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
        'mysql_origen' => [
            'driver' => 'mysql',
            'host' => env('DB_ORIGEN_HOST', '127.0.0.1'),
            'port' => env('DB_ORIGEN_PORT', '3307'),
            'database' => env('DB_ORIGEN_DATABASE', 'produccion'),
            'username' => env('DB_ORIGEN_USERNAME', 'root'),
            'password' => env('DB_ORIGEN_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'timezone' => '+00:00',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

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
            /*
             * FALLAR RAPIDO CUANDO REDIS NO ESTA. Va en la CONEXION y no en
             * `options`: predis lee `timeout` de los parametros, y puesto en
             * las opciones no hace nada —comprobado, seguia costando 2 s—.
             *
             * Medido con Redis apagado: la primera operacion costaba 2.080 ms
             * (reintentos con backoff) y las siguientes 0, porque
             * `AlmacenTolerante` ya habia degradado. Pero bajo PHP-FPM cada
             * peticion es un proceso NUEVO, asi que esos dos segundos los
             * paga CADA UNA: la plataforma queda en pie arrastrandose, que es
             * la forma de caerse que mas tarda en diagnosticarse. Con esto,
             * 265 ms.
             */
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
            /*
             * FALLAR RAPIDO CUANDO REDIS NO ESTA. Va en la CONEXION y no en
             * `options`: predis lee `timeout` de los parametros, y puesto en
             * las opciones no hace nada —comprobado, seguia costando 2 s—.
             *
             * Medido con Redis apagado: la primera operacion costaba 2.080 ms
             * (reintentos con backoff) y las siguientes 0, porque
             * `AlmacenTolerante` ya habia degradado. Pero bajo PHP-FPM cada
             * peticion es un proceso NUEVO, asi que esos dos segundos los
             * paga CADA UNA: la plataforma queda en pie arrastrandose, que es
             * la forma de caerse que mas tarda en diagnosticarse. Con esto,
             * 265 ms.
             */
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
