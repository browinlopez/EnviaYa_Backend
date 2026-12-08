<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Lista fija y no la del servicio: una migración aplicada no cambia aunque cambie el código.
    private const ROLES = [
        ['platform', 'buyer'],
        ['platform', 'courier'],
        ['platform', 'admin_gestor'],
        ['platform', 'admin_consulta'],
        ['platform', 'investor'],
        ['business', 'owner'],
        ['complex', 'complex_admin'],
        ['complex', 'guard'],
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        foreach (self::ROLES as [$scope, $name]) {
            $db->table('roles')->insertOrIgnore(['scope' => $scope, 'name' => $name]);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        foreach (self::ROLES as [$scope, $name]) {
            $db->table('roles')->where('scope', $scope)->where('name', $name)->delete();
        }
    }
};
