<?php

declare(strict_types=1);

namespace Tests\V3;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

// La base de pruebas V3 ya está migrada: cada prueba corre en una transacción que se deshace.
abstract class TestCaseV3 extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    protected array $connectionsToTransact = ['pgsql_v3'];
}
