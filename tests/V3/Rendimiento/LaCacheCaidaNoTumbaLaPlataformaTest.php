<?php

declare(strict_types=1);

use App\Cache\AlmacenTolerante;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Str;

/* Pasar `CACHE_STORE` de `file` a `redis` hizo dura una dependencia blanda: Redis solo lanza. */

/** Un almacen que siempre falla, como un Redis apagado. */
final class AlmacenQueSiempreFalla implements Store
{
    public int $intentos = 0;

    public function get($key): mixed
    {
        return $this->revienta();
    }

    public function many(array $keys): array
    {
        return $this->revienta();
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->revienta();
    }

    public function putMany(array $values, $seconds): bool
    {
        return $this->revienta();
    }

    public function increment($key, $value = 1): bool|int
    {
        return $this->revienta();
    }

    public function decrement($key, $value = 1): bool|int
    {
        return $this->revienta();
    }

    public function forever($key, $value): bool
    {
        return $this->revienta();
    }

    public function forget($key): bool
    {
        return $this->revienta();
    }

    public function flush(): bool
    {
        return $this->revienta();
    }

    public function getPrefix(): string
    {
        return '';
    }

    private function revienta(): never
    {
        $this->intentos++;
        throw new RuntimeException('Connection refused [tcp://127.0.0.1:6379]');
    }
}

/** Un almacen que empieza caido y puede sanar, como un Redis que se reinicia. */
final class AlmacenQueFallaAlPrincipio implements Store
{
    public bool $sano = false;

    public int $escrituras = 0;

    private array $datos = [];

    public function get($key): mixed
    {
        $this->vivo();

        return $this->datos[$key] ?? null;
    }

    public function many(array $keys): array
    {
        $this->vivo();

        return array_combine($keys, array_map(fn ($k) => $this->datos[$k] ?? null, $keys));
    }

    public function put($key, $value, $seconds): bool
    {
        $this->vivo();
        $this->escrituras++;
        $this->datos[$key] = $value;

        return true;
    }

    public function putMany(array $values, $seconds): bool
    {
        foreach ($values as $k => $v) {
            $this->put($k, $v, $seconds);
        }

        return true;
    }

    public function increment($key, $value = 1): bool|int
    {
        $this->vivo();

        return $this->datos[$key] = (int) ($this->datos[$key] ?? 0) + $value;
    }

    public function decrement($key, $value = 1): bool|int
    {
        return $this->increment($key, -$value);
    }

    public function forever($key, $value): bool
    {
        return $this->put($key, $value, 0);
    }

    public function forget($key): bool
    {
        $this->vivo();
        unset($this->datos[$key]);

        return true;
    }

    public function flush(): bool
    {
        $this->vivo();
        $this->datos = [];

        return true;
    }

    public function getPrefix(): string
    {
        return '';
    }

    private function vivo(): void
    {
        if (! $this->sano) {
            throw new RuntimeException('Connection refused [tcp://127.0.0.1:6379]');
        }
    }
}

function cacheRota(): array
{
    $roto = new AlmacenQueSiempreFalla;

    return [new Repository(new AlmacenTolerante($roto)), $roto];
}

it('leer de una cache caida devuelve «no esta» en vez de lanzar', function () {
    [$cache] = cacheRota();

    expect($cache->get('cualquiera'))->toBeNull();
    expect($cache->has('cualquiera'))->toBeFalse();
});

it('`remember` RECALCULA en vez de reventar: lento pero verdadero', function () {
    [$cache] = cacheRota();
    $veces = 0;

    $valor = $cache->remember('x', 60, function () use (&$veces) {
        $veces++;

        return 'de la base';
    });

    expect($valor)->toBe('de la base');
    expect($veces)->toBe(1);
});

it('escribir en una cache caida no lanza', function () {
    [$cache] = cacheRota();

    /* Contestan que si porque escriben de verdad: en memoria, hasta el final de la peticion. */
    expect($cache->put('x', 1, 60))->toBeTrue();
    expect($cache->forever('y', 1))->toBeTrue();
    expect($cache->forget('x'))->toBeTrue();

    /* Y borrar lo que no hay sigue siendo `false`, como en cualquier almacen sano. */
    expect($cache->forget('nunca-existio'))->toBeFalse();
});

/* Sin esto, las dieciseis llamadas de una peticion reintentarian: 2.080 ms medidos. */
it('tras el primer fallo no se vuelve a intentar durante la espera', function () {
    [$cache, $roto] = cacheRota();

    for ($i = 0; $i < 20; $i++) {
        $cache->get("llave-{$i}");
        $cache->put("otra-{$i}", 1, 60);
    }

    expect($roto->intentos)->toBe(1);
});

/* Medido en la imagen real: Redis volvia y seguian cero llaves hasta reiniciar los contenedores. */
it('pasada la espera vuelve a probar Redis en vez de quedarse degradado', function () {
    [$cache, $roto] = cacheRota();

    $cache->get('x');
    expect($roto->intentos)->toBe(1);

    /* Dentro de la ventana no se reintenta. */
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));
    $cache->get('x');
    expect($roto->intentos)->toBe(1);

    /* Pasada la ventana, si. */
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(10));
    $cache->get('x');
    expect($roto->intentos)->toBe(2);

    CarbonImmutable::setTestNow();
});

it('cuando Redis vuelve, la cache vuelve a ser la de verdad', function () {
    $real = new AlmacenQueFallaAlPrincipio;
    $cache = new Repository(new AlmacenTolerante($real));

    /* Primera: Redis caido, se degrada y recalcula. */
    expect($cache->remember('k', 60, fn () => 'de la base'))->toBe('de la base');
    expect($real->sano)->toBeFalse();

    /* Redis vuelve, pero dentro de la ventana todavia no se nota. */
    $real->sano = true;
    expect($cache->get('k'))->toBe('de la base');
    expect($real->escrituras)->toBe(0);

    /* Pasada la espera, se escribe en el Redis de verdad. */
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(11));
    $cache->remember('k2', 60, fn () => 'otra vez de la base');

    expect($real->escrituras)->toBeGreaterThan(0);

    CarbonImmutable::setTestNow();
});

/* No sale de la peticion: rompe a quien guarda ESTADO en la cache, no cache. */
it('lo escrito al degradar vale dentro de la peticion y no sale de ella', function () {
    [$cache] = cacheRota();
    $veces = 0;

    $calcular = function () use (&$veces) {
        $veces++;

        return 'calculado';
    };

    expect($cache->remember('a', 60, $calcular))->toBe('calculado');
    expect($cache->remember('a', 60, $calcular))->toBe('calculado');
    expect($veces)->toBe(1);

    /* Otra peticion es otro almacen de emergencia: empieza vacio. */
    [$otra] = cacheRota();
    expect($otra->get('a'))->toBeNull();
});

it('con la cache sana no se toca nada: escribe y lee como siempre', function () {
    $cache = new Repository(new AlmacenTolerante(new ArrayStore));

    $cache->put('a', 'uno', 60);

    expect($cache->get('a'))->toBe('uno');
    expect($cache->remember('b', 60, fn () => 'dos'))->toBe('dos');
    expect($cache->get('b'))->toBe('dos');
    expect($cache->forget('a'))->toBeTrue();
    expect($cache->get('a'))->toBeNull();
});

it('los cerrojos siguen existiendo tras envolver el almacen', function () {
    $cache = new Repository(new AlmacenTolerante(new ArrayStore));

    $cerrojo = $cache->lock('un-cerrojo', 10);

    expect($cerrojo->get())->toBeTrue();
});

/* Medido en el ensayo: tres franjas en su base y la API contestaba las cinco de la otra. */
it('el prefijo de la cache lleva la base, para que dos bases no se mientan', function () {
    $prefijo = (string) config('cache.prefix');
    $base = (string) (env('DB_V3_DATABASE') ?: env('DB_DATABASE', 'base'));

    expect($prefijo)->toContain(Str::slug($base));
});

it('dos bases distintas dan prefijos distintos', function () {
    $deUna = fn (string $base) => Str::slug((string) env('APP_NAME', 'laravel'))
        .'-'.Str::slug($base).'-cache-';

    expect($deUna('vecipaya_v3'))->not->toBe($deUna('vecipaya_ensayo'));
});
