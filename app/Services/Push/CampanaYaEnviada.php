<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\Marketing\PushCampaign;
use App\Support\RastroEnAuditoria;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Lo que ya llegó al teléfono no cambia: se corrige o se quita lo que la app muestra después.
final class CampanaYaEnviada
{
    /** @return int Cuántos avisos de la campana se corrigieron */
    public function corregir(PushCampaign $p, string $titulo, string $cuerpo, ?int $porQuien): int
    {
        return DB::transaction(function () use ($p, $titulo, $cuerpo, $porQuien) {
            $p = PushCampaign::whereKey($p->id)->lockForUpdate()->firstOrFail();
            $antes = ['title' => $p->title, 'body' => $p->body];

            if ($antes === ['title' => $titulo, 'body' => $cuerpo]) {
                return 0;
            }

            $p->forceFill(['title' => $titulo, 'body' => $cuerpo, 'edited_at' => now(), 'edited_by' => $porQuien])->save();
            // Mismo texto que deja EnvioDeCampana, para que la campana del negocio lo pinte igual.
            $avisos = self::susAvisos($p)->update(['message' => $titulo."\n".$cuerpo]);

            RastroEnAuditoria::anotar(PushCampaign::class, (int) $p->id, 'editada_tras_enviar', $antes,
                ['title' => $titulo, 'body' => $cuerpo, 'avisos_corregidos' => $avisos]);

            return $avisos;
        });
    }

    /** @return int Cuántos avisos salieron de la campana */
    public function retirar(PushCampaign $p, ?int $porQuien): int
    {
        return DB::transaction(function () use ($p, $porQuien) {
            $p = PushCampaign::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->withdrawn_at !== null) {
                return 0;
            }

            $p->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => $porQuien])->save();
            // Con status 0 la campana no lo lista; la fila queda para el registro.
            $avisos = self::susAvisos($p)->where('status', 1)->update(['status' => 0]);

            RastroEnAuditoria::anotar(PushCampaign::class, (int) $p->id, 'retirada_de_la_app', ['visible' => true],
                ['visible' => false, 'avisos_retirados' => $avisos]);

            return $avisos;
        });
    }

    // Desde que existen, los avisos de campaña llevan su número en `data` (datosDelEnlace).
    private static function susAvisos(PushCampaign $p): Builder
    {
        return DB::table('notifications')->where('type', EnvioDeCampana::TIPO_DE_AVISO)
            ->where('data->campaign_id', (string) $p->id);
    }
}
