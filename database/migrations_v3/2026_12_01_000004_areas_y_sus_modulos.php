<?php

use App\Support\AreasSemilla;
use App\Support\PanelModules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());

        // La V3 trae las áreas pero no qué módulo del panel ve cada una; sin esto el panel queda cerrado.
        $db->unprepared(<<<'SQL'
            CREATE TABLE app.area_modules (
                area_id bigint NOT NULL,
                module varchar(40) NOT NULL,
                can_view boolean NOT NULL DEFAULT true,
                can_manage boolean NOT NULL DEFAULT false,
                created_at timestamp with time zone NOT NULL DEFAULT now(),
                updated_at timestamp with time zone NOT NULL DEFAULT now(),
                CONSTRAINT pk_area_modules PRIMARY KEY (area_id, module),
                CONSTRAINT fk_area_modules_area_id FOREIGN KEY (area_id)
                    REFERENCES app.areas (id) ON DELETE CASCADE,
                CONSTRAINT ck_area_modules_area_id_nonnegative CHECK (area_id >= 0),
                CONSTRAINT ck_area_modules_manage_needs_view CHECK (can_view OR NOT can_manage)
            );
            CREATE TRIGGER trg_area_modules_z_updated_at BEFORE UPDATE ON app.area_modules
                FOR EACH ROW EXECUTE FUNCTION app.touch_updated_at();
            SQL);

        $todos = PanelModules::claves();

        foreach (AreasSemilla::definiciones() as $codigo => $d) {
            $existente = $db->table('areas')->where('code', $codigo)->value('id');
            $id = $existente ?? $db->table('areas')->insertGetId([
                'code' => $codigo,
                'name' => $d['name'],
                'description' => $d['description'],
                'is_system' => $d['is_system'],
                'status' => 1,
            ]);

            $gestionar = in_array('*', $d['gestionar'], true) ? $todos : $d['gestionar'];
            $ver = in_array('*', $d['ver'], true) ? $todos : $d['ver'];
            $ver = array_values(array_unique(array_merge($ver, $gestionar)));

            $filas = [];
            foreach (array_filter($ver, [PanelModules::class, 'existe']) as $modulo) {
                $filas[] = [
                    'area_id' => $id,
                    'module' => $modulo,
                    'can_view' => true,
                    'can_manage' => in_array($modulo, $gestionar, true),
                ];
            }

            $db->table('area_modules')->insertOrIgnore($filas);
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $db->unprepared('DROP TABLE IF EXISTS app.area_modules');
        $db->table('areas')->whereIn('code', array_keys(AreasSemilla::definiciones()))->delete();
    }
};
