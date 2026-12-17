<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Las llaves de las migraciones de diciembre quedaron sin índice: borrar un usuario o una venta recorría la tabla entera.
    private const INDICES = [
        'complex_unit_memberships_reviewed_by_idx' => 'app.complex_unit_memberships (reviewed_by)',
        'sales_complex_id_idx' => 'app.sales (complex_id)',
        'promoters_created_by_idx' => 'app.promoters (created_by)',
        'promoter_downloads_user_id_idx' => 'app.promoter_downloads (user_id)',
        'delivery_credits_granted_sale_id_idx' => 'app.delivery_credits (granted_sale_id)',
        'delivery_credits_used_sale_id_idx' => 'app.delivery_credits (used_sale_id)',
        'referrals_qualified_sale_id_idx' => 'app.referrals (qualified_sale_id)',
        'business_field_values_field_id_idx' => 'app.business_field_values (field_id)',
    ];

    public function up(): void
    {
        foreach (self::INDICES as $nombre => $donde) {
            DB::connection($this->getConnection())->statement("CREATE INDEX IF NOT EXISTS {$nombre} ON {$donde}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDICES) as $nombre) {
            DB::connection($this->getConnection())->statement("DROP INDEX IF EXISTS app.{$nombre}");
        }
    }
};
