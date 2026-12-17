<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

// Sin índice, borrar o actualizar la fila padre recorre la tabla hija entera para revisar la llave.
it('toda llave foránea de una columna en app tiene un índice que empieza por ella', function () {
    $sinIndice = collect(DB::select(<<<'SQL'
        SELECT c.conrelid::regclass::text AS tabla, a.attname AS columna
        FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
        WHERE c.contype = 'f' AND array_length(c.conkey, 1) = 1
          AND c.connamespace = 'app'::regnamespace
          AND NOT EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = c.conrelid AND i.indkey[0] = c.conkey[1])
        ORDER BY 1, 2
        SQL))->map(fn ($f) => "{$f->tabla}.{$f->columna}")->all();

    expect($sinIndice)->toBe([]);
});
