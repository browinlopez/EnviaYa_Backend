<?php

declare(strict_types=1);

// Rutas cuyo identificador nombra a OTRO (la tienda que se mira, el domiciliario que se asigna).
return [
    'GET v1/negocio/equipo/bitacora' => [
        'user_id' => 'Filtro del dueño por uno de sus administradores; la bitácora es de la tienda activa.',
    ],
    'GET v1/negocio/productos/esquema' => [
        'business_id' => 'Esquema del formulario por tipo de negocio; no trae datos de la tienda.',
    ],
    'GET v1/orders/geolocation/latest' => [
        'domiciliary_id' => 'Domiciliario del pedido que se sigue; lo autoriza ver-ubicacion-del-domiciliario.',
    ],
    'GET v1/product/schema' => [
        'business_id' => 'Esquema del formulario por tipo de negocio; no trae datos de la tienda.',
    ],
    'POST v1/ads/coupons/validate' => [
        'business_id' => 'La tienda donde se usaría el cupón.',
    ],
    'POST v1/businesses/affiliations/AfiliationUser' => [
        'user_id' => 'El cliente que el dueño afilia, o uno mismo; lo decide negarAfiliacionAjena.',
        'busines_id' => 'La tienda a la que se afilia; si no es la propia, solo uno mismo.',
    ],
    'POST v1/businesses/affiliations/DesafiliationUser' => [
        'user_id' => 'El cliente que el dueño desafilia, o uno mismo; lo decide negarAfiliacionAjena.',
        'busines_id' => 'La tienda de la que se sale; si no es la propia, solo uno mismo.',
    ],
    'POST v1/businesses/affiliations/toggleBusinesses' => [
        'user_id' => 'El cliente del negocio propio al que se le cambia la afiliación.',
    ],
    'POST v1/businesses/show' => [
        'busines_id' => 'La tienda que se está mirando.',
    ],
    'POST v1/chats/send-message' => [
        'busines_id' => 'Mostrador de la conversación; se ignora si no es de ninguno de los dos.',
    ],
    'POST v1/chats/user-chats' => [
        'busines_id' => 'Filtro sobre los chats propios por mostrador.',
    ],
    'POST v1/domiciliaries/showDomiciliary' => [
        'domiciliary_id' => 'Ficha de otro domiciliario; la autoriza DomiciliaryPolicy. Sin él, la propia.',
    ],
    'POST v1/domiciliaries/updateDomiciliary' => [
        'user_id' => 'El domiciliario que se edita; lo autoriza ver-y-editar-domiciliario. Sin él, uno mismo.',
    ],
    'POST v1/favorites/toggle' => [
        'busines_id' => 'La tienda que se marca como favorita.',
    ],
    'POST v1/negocio/domiciliarios' => [
        'domiciliary_id' => 'El domiciliario existente que se vincula a la tienda de la sesión.',
    ],
    'POST v1/orders/cotizar' => [
        'busines_id' => 'La tienda a la que se le cotiza.',
        'business_id' => 'La tienda a la que se le cotiza (grafía de la app nueva).',
    ],
    'POST v1/orders/orders' => [
        'busines_id' => 'La tienda a la que se le pide.',
        'business_id' => 'La tienda a la que se le pide (grafía de la app nueva).',
    ],
    'POST v1/reviews/business/by' => [
        'business_id' => 'Reseñas públicas de la tienda que se mira; sin datos de contacto.',
    ],
    'POST v1/reviews/domiciliary/by' => [
        'domiciliary_id' => 'Reseñas del domiciliario que se mira.',
    ],
    'PUT v1/negocio/pedidos/estado' => [
        'user_id' => 'El domiciliario al que se asigna el pedido; lo autoriza OrdersSalesPolicy::moverA.',
    ],
    'PUT v1/orders/update' => [
        'user_id' => 'El domiciliario al que se asigna el pedido; lo autoriza OrdersSalesPolicy::moverA.',
    ],
    'GET v1/conjunto/turnos' => [
        'user_id' => 'Filtro por celador dentro del conjunto que resuelve la puerta `conjunto`.',
    ],
];
