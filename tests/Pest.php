<?php

use Tests\V3\TestCaseV3;

// Las de la V3 corren sobre PostgreSQL ya migrado (phpunit.v3.xml), sin migrate:fresh.
pest()->extend(TestCaseV3::class)->in('V3');
