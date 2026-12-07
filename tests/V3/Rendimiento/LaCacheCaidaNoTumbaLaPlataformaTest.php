<?php

declare(strict_types=1);

use App\Cache\AlmacenTolerante;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Str;

/*
 * EL DIA QUE `CACHE_STORE` PASO DE `file` A `redis`.
 *
 * Ese cambio de una linea del .env convirtio una dependencia blanda en dura
 * sin que lo dijera ningun codigo: el almacen de ficheros NO lanza cuando
 * falla, y el de Redis SI. Medido antes de arreglarlo: con Redis apagado,
 * `GET /v1/complexes-free` devolvia 500 — y no por esa ruta, sino por
 * `AppEnMantenimiento`, que va en el grupo `api` completo y lee los ajustes
 * de la cache. Redis caido era la plataforma caida.
 */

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

/*
 * LA PARTE MENOS OBVIA Y LA QUE MAS IMPORTA.
 *
 * Sin el almacen de emergencia, cada una de las dieciseis llamadas a la cache
 * de una peticion reintentaria la conexion con su backoff. Medido contra Redis
 * apagado de verdad: 2.080 ms la primera y 0 las demas. La plataforma quedaria
 * en pie arrastrandose, que es la forma de caerse que mas tarda en verse.
 */
it('tras el primer fallo no se vuelve a intentar durante la espera', function () {
    [$cache, $roto] = cacheRota();

    for ($i = 0; $i < 20; $i++) {
        $cache->get("llave-{$i}");
        $cache->put("otra-{$i}", 1, 60);
    }

    expect($roto->intentos)->toBe(1);
});

/*
 * ESTO SALIO CORRIENDO LA IMAGEN DE PRODUCCION, NO LEYENDO CODIGO.
 *
 * Con Octane el proceso vive entre peticiones, asi que el almacen de
 * emergencia —pensado para una peticion— duraba lo que durara el worker.
 * Medido contra el contenedor: Redis apagado, tres peticiones en 200; Redis
 * encendido otra vez, seis peticiones mas, y CERO llaves escritas. La API en
 * pie y sin cache, en silencio, hasta reiniciar los contenedores.
 */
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

/*
 * Lo que se guarda al degradar NO SALE DE LA PETICION, y es la mitad que hay
 * que entender: dentro de ella hay coherencia —dos `remember` de la misma
 * llave no calculan dos veces—, pero nada se persiste. Por eso una caida de
 * Redis rompe a quien guarda ESTADO en la cache y no cache:
 * `AccesoAlConjunto` emitiria un codigo de acceso que luego no valida. Eso no
 * lo arregla esta envoltura; se arregla moviendolo a una tabla.
 */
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

/*
 * SALIO EN EL ENSAYO DEL CORTE, NO LEYENDO CODIGO.
 *
 * Con dos bases V3 contra el mismo Redis, el negocio 1 tenia TRES franjas de
 * horario en su base y la API contestaba CINCO: las del negocio 1 de la OTRA
 * base. La llave era `horario:franjas:1` y no decia de donde venia.
 *
 * Con una sola base no se nota, y por eso hay que fijarlo: se nota el dia del
 * corte, cuando la MySQL vieja y la V3 conviven, y en cualquier entorno de
 * prueba que comparta el Redis.
 */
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
