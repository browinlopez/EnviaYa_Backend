<?php

declare(strict_types=1);

namespace App\Cache;

use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Throwable;

/* Redis caido devolvia 500 en TODA la API: `AppEnMantenimiento` lee los ajustes de la cache. */
final class AlmacenTolerante implements LockProvider, Store
{
    /* Con Octane el proceso vive entre peticiones: sin esto, un Redis que vuelve no se usaba. */
    private const REINTENTAR_TRAS = 10;

    /* Al primer fallo la peticion sigue en memoria: lee «no esta» y recalcula, lento pero cierto. */
    private ?ArrayStore $deEmergencia = null;

    private ?int $degradadoDesde = null;

    /* Se anota una vez por peticion: una caida de Redis no debe inundar el log al leerlo. */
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

    /* Con SESSION_DRIVER=redis, SessionManager:140 llama a esto sobre el almacen y antes no existia. */
    public function setConnection($connection): void
    {
        if (method_exists($this->real, 'setConnection')) {
            $this->real->setConnection($connection);
        }
    }

    /* Con Redis caido el cerrojo de memoria SIEMPRE se concede: no sirve para proteger dinero. */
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
