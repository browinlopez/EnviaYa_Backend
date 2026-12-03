<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // ADR-009 §5: el rol de la app solo borra donde el código borra; dinero, papeles e historial no.
    public const CON_BORRADO = [
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
        'personal_access_tokens', 'idempotency_keys', 'device_tokens', 'notifications', 'courier_location_history',
        'business_user_favorites', 'business_customers', 'business_owners', 'user_roles', 'areas', 'area_modules',
        'platform_settings', 'media_files', 'categories', 'business_categories', 'category_business_categories',
        'product_groups', 'product_aliases', 'promotion_products', 'residential_complexes', 'complex_towers',
        'complex_units', 'complex_unit_memberships', 'complex_entry_requests', 'business_reviews', 'courier_reviews',
        'user_reviews', 'courier_documents', 'preorder_items', 'settlement_items', 'business_expenses',
        'monthly_expenses', 'coupons', 'banners', 'advertisers', 'ad_campaigns', 'featured_businesses',
    ];

    // Las que la migración 000002 ya dejó sin borrar; al deshacer siguen así.
    private const SIN_BORRADO_DE_ANTES = [
        'inventory_stocks', 'sale_status_history', 'product_price_history', 'roles', 'permissions',
        'role_permissions', 'migrations',
    ];

    public function up(): void
    {
        $rol = $this->rol();
        $tablas = implode(', ', array_map(fn ($t) => 'app.'.$t, self::CON_BORRADO));

        DB::connection($this->getConnection())->unprepared(<<<SQL
            REVOKE DELETE ON ALL TABLES IN SCHEMA app FROM {$rol};
            GRANT DELETE ON {$tablas} TO {$rol};
            ALTER DEFAULT PRIVILEGES IN SCHEMA app REVOKE DELETE ON TABLES FROM {$rol};
            SQL);
    }

    public function down(): void
    {
        $rol = $this->rol();
        $antes = implode(', ', array_map(fn ($t) => 'app.'.$t, self::SIN_BORRADO_DE_ANTES));

        DB::connection($this->getConnection())->unprepared(<<<SQL
            GRANT DELETE ON ALL TABLES IN SCHEMA app TO {$rol};
            REVOKE DELETE ON {$antes} FROM {$rol};
            ALTER DEFAULT PRIVILEGES IN SCHEMA app GRANT DELETE ON TABLES TO {$rol};
            SQL);
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }
};
