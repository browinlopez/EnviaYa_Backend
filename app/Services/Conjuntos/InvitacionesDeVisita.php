<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Exceptions\EnlaceDeVisitaCerrado;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Models\Conjunto\InvitacionDeVisita;
use App\Models\Conjunto\RegistroDeVisita;
use App\Services\AutorizacionDelResidente;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

// El residente comparte el enlace; conjunto y apartamento salen de él, nunca del formulario.
final class InvitacionesDeVisita
{
    public const TOPE_DE_PERSONAS = 30;

    // Más que esto en un día no es una reunión: es alguien repartiendo enlaces.
    public const TOPE_POR_DIA = 10;

    public const DIAS_POR_DELANTE = 60;

    public function __construct(private readonly AutorizacionDelResidente $residentes) {}

    /** @return list<array{unit_id: int, complex_id: int, complex_name: string, tower: string, apartment: string}> */
    public function apartamentosDe(int $userId): array
    {
        return DB::table('complex_unit_memberships as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->join('residential_complexes as c', 'c.id', '=', 'u.complex_id')
            ->where('m.user_id', $userId)->whereNull('m.ended_at')
            ->where('m.confirmation_status', ComplexUnitMembership::CONFIRMADA)
            ->orderBy('m.id')
            ->get(['u.id', 'c.id as complex_id', 'c.name', 't.code', 'u.unit_code'])
            ->unique('id')
            ->map(fn ($f) => [
                'unit_id' => (int) $f->id, 'complex_id' => (int) $f->complex_id, 'complex_name' => (string) $f->name,
                'tower' => (string) $f->code, 'apartment' => (string) $f->unit_code,
            ])->values()->all();
    }

    public function crear(int $userId, int $unidadId, CarbonImmutable $dia, ?string $titulo): InvitacionDeVisita
    {
        $apartamento = collect($this->apartamentosDe($userId))->firstWhere('unit_id', $unidadId);
        if ($apartamento === null || ! $this->residentes->residentesDe($unidadId)->contains($userId)) {
            throw new RuntimeException('Solo puedes invitar a un apartamento donde la administración ya te confirmó.');
        }

        return DB::transaction(function () use ($userId, $unidadId, $dia, $titulo, $apartamento) {
            // Bloquea a la persona: dos toques seguidos no pueden saltarse el tope del día.
            DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            $hay = InvitacionDeVisita::where('user_id', $userId)->where('visit_date', $dia->toDateString())->whereNull('cancelled_at')->count();
            if ($hay >= self::TOPE_POR_DIA) {
                throw new RuntimeException('Ya tienes '.self::TOPE_POR_DIA.' enlaces para ese día. Comparte uno de esos.');
            }

            $codigo = Str::lower(Str::random(24));

            return InvitacionDeVisita::create([
                'complex_id' => $apartamento['complex_id'], 'complex_unit_id' => $unidadId, 'user_id' => $userId,
                'title' => $titulo, 'visit_date' => $dia->toDateString(),
                'code_hash' => self::resumen($codigo), 'code_encrypted' => $codigo,
            ]);
        });
    }

    // El código va después de «#»: el navegador no se lo manda al servidor de la web.
    public static function enlace(InvitacionDeVisita $i): ?string
    {
        return $i->estado() === InvitacionDeVisita::VIGENTE
            ? rtrim((string) config('services.landing.url'), '/').'/visita#'.$i->code_encrypted
            : null;
    }

    /** @throws EnlaceDeVisitaCerrado */
    public function abierta(string $codigo, bool $bloquear = false): InvitacionDeVisita
    {
        $i = InvitacionDeVisita::with('unit.tower')->where('code_hash', self::resumen($codigo))
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->first();

        if (! $i) {
            throw new EnlaceDeVisitaCerrado('no_existe', 'Este enlace no es válido. Pídele uno nuevo a quien te invitó.', 404);
        }
        if ($i->estado() === InvitacionDeVisita::PASADA) {
            throw new EnlaceDeVisitaCerrado('vencido', 'Este enlace ya venció: era para una visita de otro día.');
        }
        // Quien dejó de vivir ahí ya no puede dejar entrar a nadie.
        if ($i->estado() === InvitacionDeVisita::ANULADA || ! $this->sigueSiendoResidente($i)) {
            throw new EnlaceDeVisitaCerrado('anulado', 'Esta invitación se anuló. Habla con quien te invitó.');
        }

        return $i;
    }

    /** @param  array{name: string, document: string, phone: string, vehicle: ?string, plate: ?string, policy_version: string}  $datos */
    public function registrar(string $codigo, array $datos): RegistroDeVisita
    {
        return DB::transaction(function () use ($codigo, $datos) {
            $i = $this->abierta($codigo, bloquear: true);
            $ya = $i->registros()->where('document', $datos['document'])->first();

            if ($ya && DB::table('complex_entries')->where('visit_registration_id', $ya->id)->exists()) {
                throw new EnlaceDeVisitaCerrado('ya_entro', 'Esa persona ya entró al conjunto con esta invitación.', 409);
            }
            if (! $ya && $i->registros()->count() >= self::TOPE_DE_PERSONAS) {
                throw new EnlaceDeVisitaCerrado('lleno', 'Esta invitación ya está completa. Pídele otro enlace a quien te invitó.');
            }

            $registro = $ya ?? new RegistroDeVisita(['invitation_id' => $i->id]);
            $registro->fill($datos + ['accepted_at' => now()])->save();

            return $registro;
        });
    }

    /** @return Collection<int, RegistroDeVisita> */
    public function paraHoy(int $complexId, string $documento): Collection
    {
        return RegistroDeVisita::with('invitacion.unit.tower')
            ->where('document', RegistroDeVisita::documento($documento))
            ->whereHas('invitacion', fn ($q) => $q->where('complex_id', $complexId)
                ->where('visit_date', now()->toDateString())->whereNull('cancelled_at'))
            ->orderBy('id')->get()
            ->filter(fn (RegistroDeVisita $r) => $r->invitacion !== null && $this->sigueSiendoResidente($r->invitacion))
            ->values()->toBase();
    }

    // Quienes avisaron, al llenar el enlace, que hoy vienen en carro o moto.
    /** @return Collection<int, RegistroDeVisita> */
    public function conVehiculoHoy(int $complexId): Collection
    {
        return RegistroDeVisita::with('invitacion.unit.tower')->whereNotNull('plate')
            ->whereHas('invitacion', fn ($q) => $q->where('complex_id', $complexId)
                ->where('visit_date', now()->toDateString())->whereNull('cancelled_at'))
            ->orderBy('id')->get()->toBase();
    }

    public function sigueSiendoResidente(InvitacionDeVisita $i): bool
    {
        return $this->residentes->residentesDe($i->complex_unit_id)->contains($i->user_id);
    }

    public static function resumen(string $codigo): string
    {
        return hash('sha256', Str::lower(trim($codigo)));
    }

    // La última entrada de cada uno manda: puede salir por hielo y volver a entrar.
    /**
     * @param  Collection<int, int>  $registros
     * @return Collection<int, \stdClass>
     */
    public static function entradasDe(Collection $registros): Collection
    {
        return DB::table('complex_entries')->whereIn('visit_registration_id', $registros)
            ->orderBy('id')->get(['visit_registration_id', 'created_at', 'exited_at'])->keyBy('visit_registration_id');
    }

    public static function estadoDe(?\stdClass $entrada, InvitacionDeVisita $i): string
    {
        return match (true) {
            $entrada === null => $i->estado() === InvitacionDeVisita::VIGENTE ? 'por_llegar' : 'no_llego',
            $entrada->exited_at === null => 'adentro',
            default => 'salio',
        };
    }
}
