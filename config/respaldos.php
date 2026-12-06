<?php

// RPO de una hora y RTO de dos (decisión del dueño del 2026-12-05): ver docs/RESTAURAR-LA-BASE.md.
return [

    'horario' => [
        // 48 copias horarias; lo más viejo lo cubre la copia diaria completa y su limpieza.
        'conservar_horas' => 48,
        // Sin copia horaria correcta en este tiempo, `alertas:revisar` avisa.
        'alerta_minutos' => 120,
    ],

    'prueba' => [
        // Nombre de la base desechable; el permiso de crearla y borrarla se da solo a este prefijo.
        'prefijo' => 'restauracion_prueba_',
        // Rol con permiso de crear bases; vacío = el mismo de la app.
        'usuario' => env('RESTAURACION_DB_USERNAME'),
        'clave' => env('RESTAURACION_DB_PASSWORD'),
        // Solo PostgreSQL: la base a la que se conecta para crear y borrar la desechable.
        'base_de_mantenimiento' => env('RESTAURACION_DB_MANTENIMIENTO') ?: 'postgres',
        'binarios' => env('RESTAURACION_DB_BINARY_PATH'),
        // Corre cada mes: sin una prueba correcta en este tiempo, `alertas:revisar` avisa.
        'alerta_dias' => 40,

        // Deben existir en la copia restaurada; las de dinero además no pueden tener más filas que la viva.
        'tablas' => env('DB_CONNECTION') === 'pgsql_v3'
            ? ['app.migrations', 'app.users', 'app.businesses', 'app.sales', 'app.sale_items', 'app.payments',
                'app.settlements', 'app.payouts', 'audit.audits']
            : ['migrations', 'user', 'business', 'orderssales', 'orderssales_detail', 'payments', 'settlements'],
        'dinero' => env('DB_CONNECTION') === 'pgsql_v3'
            ? ['app.sales', 'app.payments', 'app.settlements', 'app.payouts']
            : ['orderssales', 'payments', 'settlements'],

        // [hija, columna, madre, columna]: el volcado carga sin revisar llaves, así que se revisa después.
        'huerfanos' => env('DB_CONNECTION') === 'pgsql_v3'
            ? [['app.sale_items', 'sale_id', 'app.sales', 'id'], ['app.payments', 'sale_id', 'app.sales', 'id']]
            : [
                ['orderssales_detail', 'orderSales_id', 'orderssales', 'orderSales_id'],
                ['payments', 'orderSales_id', 'orderssales', 'orderSales_id'],
            ],
    ],

];
