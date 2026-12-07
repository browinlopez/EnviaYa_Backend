<?php

declare(strict_types=1);

namespace App\Cache;

use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Throwable;

/**
 * UNA CACHE CAIDA NO PUEDE TUMBAR LA PLATAFORMA.
 *
 * El dia que `CACHE_STORE` paso de `file` a `redis` se cambio, sin que lo
 * dijera ninguna linea de codigo, una dependencia blanda por una dura: el
 * almacen de ficheros NO lanza cuando falla, y el de Redis SI. Medido: con
 * Redis apagado, `GET /v1/complexes-free` devolvia **HTTP 500**, y no por esa
 * ruta — por `AppEnMantenimiento`, que va en el grupo `api` COMPLETO y lee
 * `Ajustes::valor()`, que es un `Cache::rememberForever`. O sea: Redis caido
 * era la plataforma entera caida, los 139 compradores incluidos.
 *
 * Envolver cada llamada era la otra opcion, y es la mala: son dieciseis sitios
 * en ocho servicios, y el diecisiete que alguien escriba el mes que viene no
 * lo estaria. Esto se pone UNA vez, sobre el almacen, y protege todo lo que
 * use `Cache::` sin que nadie tenga que acordarse.
 *
 * LO QUE HACE AL FALLAR, y por que:
 *
 *  - Al primer fallo, la peticion pasa a un almacen EN MEMORIA y sigue con el
 *    hasta el final. De ahi sale todo lo demas:
 *  - La primera LECTURA de cada llave devuelve «no esta», asi que
 *    `Cache::remember` recalcula: lento, pero correcto y diciendo la verdad.
 *  - Las ESCRITURAS contestan que si, porque de verdad escriben — en memoria.
 *    Dentro de la peticion eso da coherencia: dos `remember` de la misma
 *    llave devuelven lo mismo en vez de calcularlo dos veces. Al terminar la
 *    peticion se pierde, que es lo correcto para una cache y lo MALO para
 *    quien guarde estado (ver el final de esta cabecera).
 *  - Y no se reintenta: sin esto, cada una de las dieciseis llamadas de una
 *    peticion volveria a esperar la conexion con su backoff. Medido contra un
 *    Redis apagado: 2.080 ms la primera y 0 ms las demas. La plataforma
 *    quedaria en pie arrastrandose, que es la forma de caerse que mas tarda
 *    en diagnosticarse. Por eso tambien se bajo `timeout` a 0,2 s en
 *    `config/database.php`: degradar tiene que ser RAPIDO, no solo posible.
 *    Con las dos cosas, 2.080 ms pasaron a 265.
 *  - Se anota UNA vez por peticion, no una por llamada, para que una caida de
 *    Redis no inunde el log justo cuando hay que leerlo.
 *
 * Lo que esto NO arregla, dicho para que nadie lea de mas: las cosas que
 * guardan ESTADO en la cache y no cache. `AccesoAlConjunto` guarda el codigo
 * de acceso del domiciliario con cinco minutos de vida; con Redis caido ese
 * codigo se emite y no valida. Eso no lo salva ninguna envoltura: hay que
 * moverlo a una tabla el dia que importe.
 */
final class AlmacenTolerante implements LockProvider, Store
{
    /*
     * CUANTO SE AGUANTA DEGRADADO ANTES DE VOLVER A PROBAR REDIS.
     *
     * Esto NO estaba, y se vio corriendo la imagen de produccion de verdad:
     * con Octane el proceso vive entre peticiones, asi que el almacen de
     * emergencia —pensado para durar una peticion— duraba lo que durara el
     * worker. Medido: Redis apagado, tres peticiones (200 correctamente),
     * Redis encendido otra vez, seis peticiones mas... y CERO llaves escritas.
     * La API seguia en pie y sin cache ninguna, en silencio, hasta que alguien
     * reiniciara los contenedores. Un reinicio de Redis se llevaba por delante
     * todo el rendimiento que da Redis, sin un solo error que lo dijera.
     *
     * Diez segundos: suficiente para que una caida no cueste un reintento por
     * peticion, y corto para que volver no dependa de nadie.
     */
    private const REINTENTAR_TRAS = 10;

    private ?ArrayStore $deEmergencia = null;

    private ?int $degradadoDesde = null;

    private bool $yaAnotado = false;

    public function __construct(private readonly Store $real) {}

    /**
     * @template T
     *
     * @param  callable(Store): T  $sobre
     * @return T
     */
    private function tolerando(callable $sobre): mixed
    {
        if ($this->deEmergencia !== null) {
            if (CarbonImmutable::now()->getTimestamp() - (int) $this->degradadoDesde < self::REINTENTAR_TRAS) {
                return $sobre($this->deEmergencia);
            }

            /* Se cumplio la espera: se tira lo de memoria y se prueba Redis. */
            $this->deEmergencia = null;
            $this->degradadoDesde = null;
            $this->yaAnotado = false;
        }

        try {
            return $sobre($this->real);
        } catch (Throwable $e) {
            $this->deEmergencia = new ArrayStore;
            $this->degradadoDesde = CarbonImmutable::now()->getTimestamp();

            if (! $this->yaAnotado) {
                $this->yaAnotado = true;
                report($e);
            }

            return $sobre($this->deEmergencia);
        }
    }

    public function get($key): mixed
    {
        return $this->tolerando(fn (Store $s) => $s->get($key));
    }

    public function many(array $keys): array
    {
        return $this->tolerando(fn (Store $s) => $s->many($keys));
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->tolerando(fn (Store $s) => $s->put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds): bool
    {
        return $this->tolerando(fn (Store $s) => $s->putMany($values, $seconds));
    }

    public function increment($key, $value = 1): bool|int
    {
        return $this->tolerando(fn (Store $s) => $s->increment($key, $value));
    }

    public function decrement($key, $value = 1): bool|int
    {
        return $this->tolerando(fn (Store $s) => $s->decrement($key, $value));
    }

    public function forever($key, $value): bool
    {
        return $this->tolerando(fn (Store $s) => $s->forever($key, $value));
    }

    public function forget($key): bool
    {
        return $this->tolerando(fn (Store $s) => $s->forget($key));
    }

    public function flush(): bool
    {
        return $this->tolerando(fn (Store $s) => $s->flush());
    }

    public function getPrefix(): string
    {
        return $this->real->getPrefix();
    }

    /*
     * Los cerrojos. Hoy no los usa nadie, pero el almacen de Redis los ofrece
     * y envolverlo sin ellos los quitaria: `Cache::lock()` empezaria a dar
     * «no soporta cerrojos atomicos» el dia que alguien los necesite, y el
     * error no apuntaria para aca.
     *
     * Con Redis caido, el cerrojo de memoria SIEMPRE se concede. Es lo honesto
     * que se puede hacer —no hay con que coordinar— y es lo mismo que pasaba
     * con el almacen de ficheros, pero quien escriba un cerrojo tiene que
     * saberlo: no sirve para proteger dinero. Para eso esta
     * `IdempotenciaDelDinero`, que usa una TABLA.
     */
    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return $this->tolerando(function (Store $s) use ($name, $seconds, $owner) {
            if (! $s instanceof LockProvider) {
                return (new ArrayStore)->lock($name, $seconds, $owner);
            }

            return $s->lock($name, $seconds, $owner);
        });
    }

    public function restoreLock($name, $owner): Lock
    {
        return $this->tolerando(function (Store $s) use ($name, $owner) {
            if (! $s instanceof LockProvider) {
                return (new ArrayStore)->restoreLock($name, $owner);
            }

            return $s->restoreLock($name, $owner);
        });
    }
}
