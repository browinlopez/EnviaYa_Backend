<?php

declare(strict_types=1);

namespace Tests\V3;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// La base de pruebas V3 ya está migrada: cada prueba corre en una transacción que se deshace.
abstract class TestCaseV3 extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    protected array $connectionsToTransact = ['pgsql_v3'];

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * CADA PRUEBA ARRANCA CON LA CACHE VACIA.
         *
         * El almacen de pruebas es `array` (phpunit.v3.xml), que vive en el
         * proceso y NO se deshace con la transaccion. Sin esto, una prueba
         * que cachea el horario de un negocio se lo presta a la siguiente,
         * cuyas filas ya se deshicieron: la segunda leeria un horario que en
         * su base no existe, y pasaria o fallaria segun el orden de los
         * ficheros. Es la clase de fallo que no deja ningun error.
         */
        Cache::flush();

        // Ninguna prueba sale a la red: Bold, OSRM o Google se simulan con `Http::fake` en cada una.
        Http::preventStrayRequests();
    }
}
