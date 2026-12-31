<?php

return [
    // Decisión del dueño (29-12-2026): todo pedido de la app pasa por preorden y lo confirma la tienda.
    'solo_con_preorden' => (bool) env('PEDIDOS_SOLO_CON_PREORDEN', true),
];
