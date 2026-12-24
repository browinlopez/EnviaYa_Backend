<?php

// Avisos al equipo de VeciPa'Ya, nunca a usuarios: los revisa `alertas:revisar` cada cinco minutos.
return [

    // Separadas por comas; sin ninguna, las alertas solo quedan en el registro.
    'correo' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ALERTAS_CORREO', '')),
    ))),

    // Lo que sigue igual se recuerda una vez al día y en un solo correo: cada hora llenaba el buzón.
    'repetir_cada_minutos' => (int) (env('ALERTAS_REPETIR_MINUTOS') ?: 24 * 60),

    'errores' => [
        'minutos' => 10,
        'maximo' => (int) (env('ALERTAS_ERRORES_MAXIMO') ?: 20),
    ],

    // Revisiones seguidas (una cada cinco minutos) con Bold sin contestar antes de avisar.
    'bold' => [
        'revisiones_antes_de_avisar' => (int) (env('ALERTAS_BOLD_REVISIONES') ?: 3),
    ],

    // Cobros de Bold confirmados en la ventana sin ningún aviso de Bold: el aviso no está llegando.
    'aviso_bold' => [
        'horas' => (int) (env('ALERTAS_AVISO_BOLD_HORAS') ?: 24),
        'cobros_minimos' => (int) (env('ALERTAS_AVISO_BOLD_COBROS') ?: 2),
    ],

    'colas' => [
        'fallidos_en_una_hora' => 5,
    ],

    'respaldos' => [
        // La copia completa corre a diario a las 02:30: dos horas de margen antes de avisar.
        'diario_horas' => 26,
    ],

    // Minutos sin terminar a partir de los cuales un barrido programado se da por detenido.
    'barridos' => [
        'pedidos:recordar-programados' => 15,
        'pagos:vencer-cobros' => 30,
        'pagos:consultar-devoluciones' => 120,
        'liquidaciones:diarias' => 26 * 60,
    ],

];
