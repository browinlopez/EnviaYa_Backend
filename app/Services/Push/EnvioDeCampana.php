<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\Marketing\PushCampaign;
use App\Queries\DestinatariosDePush;
use Illuminate\Support\Facades\DB;

class EnvioDeCampana
{
    public const TIPO_DE_AVISO = 'anuncio';

    private const POR_TANDA = 1000;

    public function __construct(private readonly Notificador $notificador) {}

    /**
     * @return array{recipients: int, devices: int}|null
     */
    public function enviar(int $campanaId, bool $soloSiLeToca = false): ?array
    {
        // Todo junto: o queda enviada con sus avisos y sus lotes, o no pasó nada y se reintenta.
        return DB::transaction(function () use ($campanaId, $soloSiLeToca) {
            // Con la fila bloqueada, el segundo de un doble toque espera y ya la ve enviada.
            $p = PushCampaign::whereKey($campanaId)->lockForUpdate()->first();

            if ($p === null || $p->sent_at !== null || $p->state === PushCampaign::CANCELADA
                || ($soloSiLeToca && ! $p->leToca())) {
                return null;
            }

            $usuarios = DestinatariosDePush::consulta($p->segment ?? [])->pluck('u.id')->all();

            $p->forceFill([
                'state' => PushCampaign::ENVIADA,
                'sent_at' => now(),
                'recipients_count' => count($usuarios),
                'delivered_count' => 0,
                'failed_count' => 0,
            ])->save();

            $this->dejarEnLaCampana($p, $usuarios);

            $dispositivos = $this->notificador->encolar($p, $usuarios);
            $p->forceFill(['devices_count' => $dispositivos])->save();

            return ['recipients' => count($usuarios), 'devices' => $dispositivos];
        });
    }

    /** @param  list<int>  $usuarios */
    private function dejarEnLaCampana(PushCampaign $p, array $usuarios): void
    {
        $fila = [
            'type' => self::TIPO_DE_AVISO,
            // La campana del negocio solo pinta el texto: sin el título aquí se perdería.
            'message' => $p->title."\n".$p->body,
            'data' => json_encode($this->notificador->datosDelEnlace($p)),
            'is_read' => false,
            'notified_at' => now(),
            'status' => 1,
        ];

        foreach (array_chunk($usuarios, self::POR_TANDA) as $tanda) {
            DB::table('notifications')->insert(array_map(fn ($id) => ['user_id' => $id] + $fila, $tanda));
        }
    }
}
