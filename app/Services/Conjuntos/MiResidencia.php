<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexUnitMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Dónde vive la persona hoy: su dirección principal. Una sola, o ninguna.
final readonly class MiResidencia
{
    private function __construct(
        public int $complexId,
        public string $conjunto,
        public int $unidadId,
        public string $torre,
        public string $apartamento,
        public string $estado,
        public Carbon $desde,
    ) {}

    public static function de(int $userId): ?self
    {
        $f = DB::table('complex_unit_memberships as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->join('residential_complexes as c', 'c.id', '=', 'u.complex_id')
            ->where('m.user_id', $userId)->whereNull('m.ended_at')->where('c.status', 1)
            ->orderByRaw('m.confirmation_status = ? desc', [ComplexUnitMembership::CONFIRMADA])->orderByDesc('m.id')
            ->first(['c.id as complex_id', 'c.name', 'u.id as unidad', 't.code', 'u.unit_code', 'm.confirmation_status', 'm.started_at']);

        return $f === null ? null : new self(
            (int) $f->complex_id, (string) $f->name, (int) $f->unidad, (string) $f->code, (string) $f->unit_code,
            (string) $f->confirmation_status, Carbon::parse($f->started_at)->startOfSecond(),
        );
    }

    public function confirmada(): bool
    {
        return $this->estado === ComplexUnitMembership::CONFIRMADA;
    }
}
