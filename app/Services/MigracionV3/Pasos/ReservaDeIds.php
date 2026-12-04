<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\HistoriaDeVentas;

// Los ids de MySQL se conservan: antes de cargar, cada secuencia salta encima del mayor del origen.
final class ReservaDeIds implements Paso
{
    /** @var array<string, array{0: string, 1: string}> tabla V3 => [tabla de origen, columna id] */
    public const CONSERVADOS = [
        'users' => ['user', 'user_id'], 'buyers' => ['buyer', 'buyer_id'], 'owners' => ['owner', 'owner_id'],
        'couriers' => ['domiciliary', 'domiciliary_id'], 'businesses' => ['business', 'busines_id'],
        'organizations' => ['business', 'busines_id'], 'media_files' => ['media_files', 'id'],
        'personal_access_tokens' => ['personal_access_tokens', 'id'], 'device_tokens' => ['device_tokens', 'id'],
        'business_customers' => ['business_user_affiliations', 'id'], 'business_user_favorites' => ['business_user_favorites', 'id'],
        'business_reviews' => ['business_reviews', 'reviews_id'], 'residential_complexes' => ['residential_complexes', 'complex_id'],
        'complex_staff' => ['complex_staff', 'id'], 'complex_shifts' => ['complex_shifts', 'id'],
        'user_addresses' => ['user_address', 'address_id'], 'product_groups' => ['product_groups', 'group_id'],
        'products' => ['products', 'products_id'], 'product_aliases' => ['product_aliases', 'alias_id'],
        'catalog_uploads' => ['catalog_uploads', 'catalog_upload_id'], 'business_products' => ['products_business', 'busines_products_id'],
        'promotions' => ['promotions', 'promotion_id'], 'promotion_products' => ['promotion_products', 'id'],
        'advertisers' => ['advertisers', 'id'], 'coupons' => ['coupons', 'id'],
        'store_credits' => ['store_credits', 'id'], 'payments' => ['payments', 'payments_id'],
        'payment_intents' => ['payment_intents', 'id'], 'store_credit_movements' => ['store_credit_movements', 'id'],
        'cash_movements' => ['cash_movements', 'id'], 'cash_deposits' => ['cash_deposits', 'id'],
        'courier_location_history' => ['order_geolocation', 'geolocation_id'], 'courier_reviews' => ['domiciliary_reviews', 'reviews_id'],
        'safety_incidents' => ['safety_incidents', 'id'], 'chats' => ['chats', 'chat_id'],
        'chat_participants' => ['chat_participants', 'participant_id'], 'messages' => ['messages', 'message_id'],
        'preorders' => ['preorders', 'id'], 'preorder_events' => ['preorder_events', 'id'],
        'notifications' => ['notifications', 'notification_id'], 'support_requests' => ['pqrs', 'id'],
        'client_errors' => ['client_errors', 'id'], 'complex_entries' => ['complex_entries', 'id'],
        'settlements' => ['settlements', 'id'], 'settlement_items' => ['settlement_items', 'id'],
        'business_expenses' => ['gastos_del_negocio', 'gasto_id'], 'monthly_expenses' => ['gastos_del_mes', 'id'],
        'invoices' => ['invoices', 'invoice_id'], 'platform_settings' => ['platform_settings', 'id'],
        'categories' => ['category', 'category_id'], 'category_business_categories' => ['category_category_business', 'id'],
        'areas' => ['areas', 'id'], 'audits' => ['audits', 'id'],
    ];

    public function nombre(): string
    {
        return 'reserva_de_ids';
    }

    public function ejecutar(Contexto $c): int
    {
        $topes = [];
        foreach (self::CONSERVADOS as $tabla => [$origen, $columna]) {
            $topes[$tabla] = (int) collect($c->filas($origen))->max($columna);
        }

        // Pedidos y mostrador comparten `sales`: el mostrador va detrás de los pedidos.
        $historia = new HistoriaDeVentas($c);
        $topes['sales'] = $historia->desfaseDelMostrador() + (int) collect($c->filas('ventas_mostrador'))->max('venta_id');
        $topes['sale_items'] = $historia->desfaseDeLineasDelMostrador() + (int) collect($c->filas('ventas_mostrador_lineas'))->max('linea_id');

        $n = 0;
        foreach ($topes as $tabla => $tope) {
            if ($tope > 0) {
                $c->reservarHasta($tabla, $tope);
                $n++;
            }
        }

        return $n;
    }
}
