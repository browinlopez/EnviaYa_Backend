<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\Marketing\DailyPushMessage;
use App\Models\Marketing\DailyPushSlot;
use App\Models\Marketing\PushCampaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// A su hora deja una campaña programada con el texto que toca; la manda `push:enviar-programadas`.
class MensajesDeTodosLosDias
{
    // Pasado este margen el mensaje de hoy ya no sale: un «buenos días» a mediodía llega tarde.
    public const MINUTOS_DE_MARGEN = 20;

    private const COMPRADORES = ['roles' => [1]];

    /** @return list<int> las campañas creadas */
    public function programarLosQueTocan(?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $creadas = [];

        foreach (DailyPushSlot::query()->where('is_active', true)->orderBy('position')->pluck('id') as $id) {
            $campana = DB::transaction(function () use ($id, $ahora) {
                $slot = DailyPushSlot::query()->lockForUpdate()->find($id);
                if (! $slot || ! $slot->is_active) {
                    return null;
                }
                $hora = $this->horaDeHoy($slot, $ahora);

                if ($ahora->lt($hora) || $ahora->gt($hora->addMinutes(self::MINUTOS_DE_MARGEN))
                    || $slot->last_programmed_on?->isSameDay($ahora)) {
                    return null;
                }

                $mensaje = $this->siguiente($slot);
                if ($mensaje === null) {
                    return null;
                }

                $p = PushCampaign::create([
                    'title' => $mensaje->title,
                    'body' => $mensaje->body,
                    'link_type' => 'none',
                    'segment' => self::COMPRADORES,
                    'scheduled_at' => $hora,
                    'state' => PushCampaign::PROGRAMADA,
                ]);

                $slot->forceFill(['last_programmed_on' => $ahora->toDateString(), 'last_message_id' => $mensaje->id])->save();

                return (int) $p->getKey();
            });

            if ($campana !== null) {
                $creadas[] = $campana;
            }
        }

        return $creadas;
    }

    // El que sigue al último que salió; al llegar al final vuelve al primero.
    public function siguiente(DailyPushSlot $slot): ?DailyPushMessage
    {
        $activos = DailyPushMessage::query()->where('slot_id', $slot->id)->where('is_active', true)->orderBy('id');

        return (clone $activos)->where('id', '>', (int) $slot->last_message_id)->first() ?? $activos->first();
    }

    /** @return list<array<string, mixed>> */
    public function listado(): array
    {
        return DailyPushSlot::query()->with('messages')->orderBy('position')->get()
            ->map(function (DailyPushSlot $s) {
                $sigue = $this->siguiente($s);

                return [
                    'id' => $s->id,
                    'code' => $s->code,
                    'name' => $s->name,
                    'send_time' => substr((string) $s->send_time, 0, 5),
                    'is_active' => $s->is_active,
                    'last_programmed_on' => $s->last_programmed_on?->toDateString(),
                    'next_message_id' => $sigue?->id,
                    'messages' => $s->messages->map(fn (DailyPushMessage $m) => [
                        'id' => $m->id, 'title' => $m->title, 'body' => $m->body, 'is_active' => $m->is_active,
                    ])->all(),
                ];
            })->all();
    }

    private function horaDeHoy(DailyPushSlot $slot, CarbonImmutable $ahora): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', (string) $slot->send_time) + [0, 0]);

        return $ahora->setTime($h, $m);
    }
}
