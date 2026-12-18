<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Cache\AlmacenTolerante;
use App\Support\DatosDelEmisor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * LO QUE ESTÁ MAL CONFIGURADO Y NO DA NINGÚN ERROR.
 *
 * Hay una clase de fallo que no se ve en ninguna prueba y no sale en ningún
 * registro: la variable de entorno que está puesta, con un valor plausible, y
 * que hace algo distinto de lo que quien la escribió creía. No falla al
 * desplegar; falla el día que alguien firma un acuerdo, paga un pedido o
 * intenta registrarse.
 *
 * Los cinco de acá se encontraron leyendo el `.env` de producción del
 * 16 de noviembre de 2026, no las pruebas. Las pruebas estaban todas en verde.
 *
 *     php artisan configuracion:comprobar
 *
 * NO COMPRUEBA NADA QUE VIVA FUERA DEL SERVIDOR. Si la clave de Google está
 * restringida por IP, si el alias de correo está verificado en Gmail, si el
 * bucket de respaldos es privado: eso se decide en la consola de cada
 * proveedor y desde acá no se ve. Lo que sí se ve es lo que el servidor cree,
 * y es donde estaban los cinco.
 *
 * `bold:comprobar` sigue aparte, porque hace más que leer configuración: con
 * `--simular` crea un pedido y se manda un aviso firmado. Este solo mira.
 */
class ComprobarLaConfiguracion extends Command
{
    protected $signature = 'configuracion:comprobar';

    protected $description = 'Dice qué está mal configurado sin dar ningún error: documentos, correo, medios y respaldos';

    /** Cuántos problemas se encontraron. Es el código de salida. */
    private int $problemas = 0;

    public function handle(): int
    {
        /*
         * Se pone a cero acá y no solo en la declaración: Artisan reutiliza la
         * instancia del comando mientras viva el proceso, así que dos llamadas
         * seguidas —una prueba, un `Artisan::call()` repetido— arrastrarían la
         * cuenta de la anterior y la segunda saldría con un número inventado.
         */
        $this->problemas = 0;

        $this->newLine();
        $this->line('  <options=bold>CONFIGURACIÓN QUE NO AVISA CUANDO ESTÁ MAL</>');
        $this->newLine();

        $this->losDocumentos();
        $this->elCorreo();
        $this->lasFotos();
        $this->losRespaldos();
        $this->elCobro();
        $this->laCache();

        $this->newLine();

        if ($this->problemas === 0) {
            $this->info('  Nada que arreglar por acá.');
            $this->newLine();

            return self::SUCCESS;
        }

        $this->warn("  {$this->problemas} cosa(s) por arreglar. Ninguna da error hoy: por eso están.");
        $this->newLine();

        /*
         * Devuelve 1 para que esto se pueda encadenar en un arranque o en un
         * trabajo del CI y falle. Un comando que informa y siempre sale con 0
         * solo sirve si alguien se acuerda de leerlo.
         */
        return self::FAILURE;
    }

    /** El acuerdo del domiciliario y el comprobante de entrega. */
    private function losDocumentos(): void
    {
        $this->titulo('Documentos que la plataforma firma');

        $faltan = DatosDelEmisor::faltantes();

        foreach (array_keys(DatosDelEmisor::OBLIGATORIOS) as $variable) {
            $falta = in_array($variable, $faltan, true);

            $this->fila(
                $variable,
                ! $falta,
                $falta
                    ? 'VACÍA — el documento sale sin esto y no se queja'
                    : 'puesta',
            );
        }

        if ($faltan !== []) {
            $this->detalle(
                'La plantilla envuelve estos datos en un `@if`, así que el PDF no se '
                .'rompe: la cláusula no se imprime y queda una raya para firmar a mano. '
                .'Un acuerdo sin el NIT ni el representante legal de quien lo firma es '
                .'más débil de lo que parece.',
            );
        }
    }

    /**
     * Que el remitente no sea el del esqueleto de Laravel.
     *
     * ACÁ HABÍA UNA COMPROBACIÓN DE QUE EL REMITENTE Y LA CUENTA SMTP FUERAN
     * DEL MISMO DOMINIO, y se quitó porque daba un FALLO sobre algo que
     * funciona: `gerencia@vecipaya.com` entregado por una cuenta de Gmail
     * viene funcionando en producción. Con `DMARC p=none` nadie rechaza por
     * desalineación, y Gmail firma con su propio DKIM.
     *
     * Marcar eso como problema es justo lo que este comando no debe hacer: un
     * aviso que sale cuando no pasa nada se vuelve ruido, y el ruido es lo que
     * hace que nadie lea los avisos que sí importan. Desde el servidor no se
     * puede ver lo que decide el caso —si el alias está verificado en Gmail—,
     * así que no se opina.
     *
     * Lo que SÍ se puede ver y sí es un fallo en todos los casos: que el
     * remitente sea `hello@example.com`, el valor del esqueleto de Laravel. Si
     * `MAIL_FROM_ADDRESS` falta, TODO el correo de la plataforma sale con un
     * remitente de un dominio ajeno y un SMTP serio lo rechaza entero. No es
     * «no llega un correo»: son todos.
     */
    private function elCorreo(): void
    {
        $this->titulo('Correo');

        $remitente = (string) config('mail.from.address');
        $delEsqueleto = $remitente === '' || str_ends_with($remitente, '@example.com');

        $this->fila(
            'MAIL_FROM_ADDRESS',
            ! $delEsqueleto,
            $delEsqueleto
                ? ($remitente ?: '(vacío)').' — es el valor del esqueleto de Laravel'
                : $remitente,
        );

        $alertas = (array) config('alertas.correo');

        // Sin destino las alertas de `alertas:revisar` solo quedan en el registro, que nadie lee.
        $this->fila(
            'ALERTAS_CORREO',
            $alertas !== [],
            $alertas === [] ? 'VACÍA — las alertas de la operación no le llegan a nadie' : implode(', ', $alertas),
        );

        if ($delEsqueleto) {
            $this->detalle(
                'Con este remitente TODO el correo de la plataforma sale de un dominio '
                .'que no es nuestro, y un SMTP serio rechaza o marca como basura un '
                .'remitente que no coincide con el dominio autenticado. El fallo no es '
                .'«no llega un correo»: son todos, incluida la verificación de cuenta.',
            );
        }
    }

    /** Por dónde se sirven las fotos del catálogo. */
    private function lasFotos(): void
    {
        $this->titulo('Medios');

        $url = (string) config('filesystems.disks.r2.url');
        $esDeEnsayo = str_contains($url, '.r2.dev');

        $this->fila(
            'R2_PUBLIC_URL',
            $url !== '' && ! $esDeEnsayo,
            match (true) {
                $url === '' => 'sin poner — las fotos no se pueden enseñar',
                $esDeEnsayo => 'dominio r2.dev — limitado a propósito por Cloudflare',
                default => $url,
            },
        );

        if ($esDeEnsayo) {
            $this->detalle(
                'El dominio r2.dev lo limita Cloudflare a propósito y pide uno propio '
                .'para producción. Son TODAS las fotos del catálogo: cuando el límite '
                .'muerde, la app se queda con cuadros en blanco y no hay error en el '
                .'servidor que lo explique. Se ata un subdominio propio al bucket en '
                .'Cloudflare y se cambia esta variable; no hay que tocar código.',
            );
        }
    }

    /**
     * Que la copia de la base no esté legible por quien tenga las llaves.
     *
     * AUSENTE Y VACÍA NO SON LO MISMO, y la diferencia la encontré poniéndola
     * vacía yo en un `.env` y comprobándolo:
     *
     *   ausente          -> `null` -> `shouldEncrypt()` da FALSE -> no cifra
     *   presente y vacía -> `''`   -> `shouldEncrypt()` da TRUE
     *
     * `EncryptBackupArchive::shouldEncrypt()` solo se rinde con `null`, así
     * que con la cadena vacía Spatie llama a `ZipArchive::setPassword('')` y
     * marca cada entrada como cifrada. El respaldo no sale sin cifrar: SALE
     * ROTO. Y eso es peor, porque una copia que no se puede abrir pasa por
     * copia hasta el día que hay que restaurarla.
     *
     * Por eso se distinguen los dos casos en vez de decir «vacía» a los dos.
     * En un panel de despliegue, crear la clave y dejarla en blanco es lo que
     * pasa de verdad.
     */
    private function losRespaldos(): void
    {
        $this->titulo('Respaldos');

        $clave = config('backup.backup.password');
        $rota = $clave !== null && trim((string) $clave) === '';
        $sinCifrar = $clave === null;

        $this->fila(
            'BACKUP_ARCHIVE_PASSWORD',
            ! $rota && ! $sinCifrar,
            match (true) {
                $rota => 'PUESTA Y VACÍA — Spatie cifra con contraseña vacía y el respaldo sale roto',
                $sinCifrar => 'sin poner — la copia va sin cifrar',
                default => 'puesta',
            },
        );

        if ($rota) {
            $this->detalle(
                'Quitar la variable es mejor que dejarla en blanco: ausente da null y '
                .'`EncryptBackupArchive::shouldEncrypt()` no cifra; en blanco da cadena '
                .'vacía, que para esa comprobación es un valor válido. Entonces se llama '
                .'a ZipArchive::setPassword("") y el archivo queda marcado como cifrado '
                .'sin contraseña con la que abrirlo. Una copia que no se puede restaurar '
                .'pasa por copia hasta el día que hace falta.',
            );
        }

        if ($sinCifrar) {
            $this->detalle(
                'El volcado de la base entera se sube sin cifrar, y las llaves de R2 '
                .'viven en el mismo fichero de entorno que estas líneas. Por separado '
                .'son dos descuidos; juntos son la base de datos completa a un curl.',
            );
        }
    }

    /**
     * El entorno de Bold, que decide si el aviso de pago se puede falsificar.
     *
     * Lo comprueba `bold:comprobar` con mucho más detalle. Acá solo está
     * porque es la variable más caliente del fichero y quien corra esto tiene
     * que verla, aunque venga a mirar otra cosa.
     */
    private function elCobro(): void
    {
        $this->titulo('Cobro');

        $entorno = (string) config('services.bold.entorno');
        $enProduccion = app()->environment('production');
        $bien = ! $enProduccion || $entorno === 'produccion';

        $this->fila(
            'BOLD_ENTORNO',
            $bien,
            $bien
                ? $entorno
                : $entorno.' con APP_ENV=production — el aviso de pago acepta firma vacía',
        );

        if (! $bien) {
            $this->detalle(
                'En pruebas se admite una firma HMAC calculada con clave VACÍA, porque '
                .'así firma Bold en su entorno de ensayo. En producción eso significa '
                .'que quien conozca POST /v1/webhooks/bold puede marcar un pedido como '
                .'pagado sin pagarlo. Corre `php artisan bold:comprobar`.',
            );
        }
    }

    /* Las tres filas salieron de medir, no de leer: ninguno de los fallos daba error. */
    private function laCache(): void
    {
        $this->titulo('Cache');

        $almacen = (string) config('cache.default');
        $vivo = true;
        $porque = '';

        try {
            /* Contra la conexion cruda: via `Cache::` la envoltura se traga el fallo y decia «responde». */
            if ($almacen === 'redis') {
                Redis::connection('cache')->ping();
            }
        } catch (Throwable $e) {
            $vivo = false;
            $porque = $e->getMessage();
        }

        $this->fila(
            "CACHE_STORE={$almacen}",
            /* Fuera de produccion `array` es lo correcto: igual que `BOLD_ENTORNO`. */
            (! app()->environment('production') || $almacen === 'redis') && $vivo,
            match (true) {
                $almacen === 'file' => 'ficheros — cada contenedor con su copia; `forget` solo limpia la suya',
                $almacen === 'database' => 'la base — cada lectura de caché es una consulta más a PostgreSQL',
                $almacen === 'array' => 'memoria — se pierde al terminar cada petición',
                ! $vivo => 'NO responde',
                default => 'responde en '.(string) config('database.redis.cache.host'),
            },
        );

        if ($almacen === 'database' && app()->environment('production')) {
            $this->detalle(
                'La caché vive en la misma base a la que intenta ahorrarle consultas, asi que '
                .'cada acierto es una consulta igual. Y `AlmacenTolerante`, los tiempos de espera '
                .'y el prefijo con la base no hacen NADA mientras esto no sea `redis`: son del '
                .'driver de Redis. Medido en local: el esquema de producto baja de 12 consultas a 1.',
            );
        }

        /* El cliente que falta no se nota hasta que `CACHE_STORE=redis` tumba la API. */
        if ($almacen === 'redis') {
            $cliente = (string) config('database.redis.client');
            $hay = $cliente === 'predis'
                ? class_exists('Predis\\Client')
                : extension_loaded('redis');

            $this->fila(
                "REDIS_CLIENT={$cliente}",
                $hay,
                match (true) {
                    $hay => 'disponible',
                    $cliente === 'predis' => 'predis/predis NO instalado — composer install',
                    default => 'la extension `redis` NO esta en esta imagen — usa REDIS_CLIENT=predis',
                },
            );
        }

        if ($almacen === 'redis' && ! $vivo) {
            $this->detalle(
                'Redis no contesta. La plataforma SIGUE EN PIE —`AlmacenTolerante` lee '
                .'de la base en su lugar— pero cada peticion paga el intento fallido y '
                .'todo va mas lento. Ya nada deja de funcionar: lo ultimo que guardaba '
                .'ESTADO en la cache eran los codigos de la porteria, y estan en tabla. '
                .'Dijo: '.$porque,
            );
        }

        /* De `config()` y no `env()`: tras `config:cache` esta fila daba FALTA teniendolo bien. */
        $porDefecto = (string) config('database.default');
        $base = (string) (config('database.connections.pgsql_v3.database')
            ?: config("database.connections.{$porDefecto}.database", 'base'));
        $prefijo = (string) config('cache.prefix');
        $llevaLaBase = $base !== '' && str_contains($prefijo, Str::slug($base));

        $this->fila(
            'el prefijo lleva la base',
            $llevaLaBase,
            $llevaLaBase ? $prefijo : "{$prefijo} — SIN la base: dos entornos con un Redis se mienten",
        );

        if ($almacen !== 'redis') {
            return;
        }

        /* Separa «mas lento» de «plataforma caida», y se desactiva con solo tocar el registro. */
        $envuelto = Cache::store('redis')->getStore() instanceof AlmacenTolerante;

        $this->fila(
            'tolerancia a Redis caido',
            $envuelto,
            $envuelto ? 'puesta' : 'SIN PONER — un Redis caido devuelve 500 en toda la API',
        );

        if (! $envuelto) {
            $this->detalle(
                'Medido: sin la envoltura y con Redis apagado, GET /v1/complexes-free '
                .'devolvia 500. No por esa ruta: por `AppEnMantenimiento`, que va en el '
                .'grupo `api` completo y lee los ajustes de la cache. Revisa el '
                .'`Cache::extend` de AppServiceProvider.',
            );
        }

        $prefijoRedis = (string) config('database.redis.options.prefix');

        $this->fila(
            'REDIS_PREFIX',
            $prefijoRedis !== '' && ! str_starts_with($prefijoRedis, 'laravel'),
            $prefijoRedis === ''
                ? 'VACIO — se comparten llaves con cualquier otro proyecto del mismo Redis'
                : $prefijoRedis,
        );
    }

    /* ================================================================== */

    private function titulo(string $que): void
    {
        $this->line("  <options=bold>{$que}</>");
    }

    private function fila(string $que, bool $bien, string $detalle): void
    {
        if (! $bien) {
            $this->problemas++;
        }

        $marca = $bien ? '<fg=green>OK   </>' : '<fg=red>FALTA</>';

        $this->line("  {$marca} ".str_pad($que, 26)." {$detalle}");
    }

    private function detalle(string $texto): void
    {
        foreach (explode("\n", wordwrap($texto, 72)) as $linea) {
            $this->line("         <fg=gray>{$linea}</>");
        }

        $this->newLine();
    }
}
