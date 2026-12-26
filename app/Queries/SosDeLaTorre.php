<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\SafetyIncident;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Los SOS para la Torre: quién, dónde, desde cuándo y si alguien ya lo atendió.
class SosDeLaTorre
{
    // Un SOS de hace dos días sin atender sigue siendo un pendiente; los atendidos se ven 24 h.
    private const HORAS_ATENDIDOS = 24;

    /** @return list<array<string, mixed>> */
    public function abiertos(): array
    {
        return $this->base()
            ->where(fn ($q) => $q->whereNull('i.attended_at')
                ->orWhere('i.attended_at', '>=', now()->subHours(self::HORAS_ATENDIDOS)))
            ->where('i.status', '<>', SafetyIncident::CERRADO)
            ->orderByRaw('i.attended_at IS NOT NULL')->orderByDesc('i.created_at')
            ->limit(50)->get()->map(fn ($f) => $this->forma($f))->all();
    }

    /** @return array<string, mixed>|null */
    public function fila(int $id): ?array
    {
        $f = $this->base()->where('i.id', $id)->first();

        return $f ? $this->forma($f) : null;
    }

    private function base(): Builder
    {
        return DB::table('safety_incidents as i')
            ->leftJoin('users as r', 'r.id', '=', 'i.reported_by')
            ->leftJoin('businesses as b', 'b.id', '=', 'i.business_id')
            ->leftJoin('users as a', 'a.id', '=', 'i.attended_by')
            ->where('i.is_sos', true)
            ->select(['i.id', 'i.type', 'i.status', 'i.latitude', 'i.longitude', 'i.location', 'i.created_at',
                'i.courier_id', 'i.business_id', 'b.name as business_name', 'r.name as reporter_name',
                'r.phone as reporter_phone', 'i.attended_at', 'a.name as attended_by_name']);
    }

    /** @return array<string, mixed> */
    private function forma(object $f): array
    {
        return [
            'id' => (int) $f->id,
            'quien' => $f->courier_id !== null ? 'domiciliario' : 'tendero',
            'name' => $f->reporter_name,
            'phone' => $f->reporter_phone,
            'business_name' => $f->business_name,
            'type' => array_flip(SafetyIncident::TIPOS_V3)[$f->type] ?? $f->type,
            'lat' => $f->latitude !== null ? (float) $f->latitude : null,
            'lng' => $f->longitude !== null ? (float) $f->longitude : null,
            'location' => $f->location,
            'created_at' => $f->created_at,
            'attended_at' => $f->attended_at,
            'attended_by' => $f->attended_by_name,
            'state' => (int) $f->status,
        ];
    }
}
