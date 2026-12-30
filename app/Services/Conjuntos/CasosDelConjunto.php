<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCase;
use App\Models\Conjunto\ComplexStaff;
use App\Services\FotosDeCasos;
use App\Support\Like;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// PQRS entre el vecino y la administración. Las ve solo quien la escribió: ni su propia casa.
final class CasosDelConjunto
{
    // Años que se conserva un caso cerrado, por si se vuelve a discutir.
    public const ANIOS_CERRADO = 2;

    public function __construct(private readonly FotosDeCasos $fotos) {}

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<UploadedFile>  $fotos
     */
    public function abrir(MiResidencia $r, int $quien, array $datos, array $fotos): ComplexCase
    {
        return DB::transaction(function () use ($r, $quien, $datos, $fotos) {
            // El consecutivo es por conjunto y año: sin el candado, dos vecinos a la vez tomarían el mismo.
            DB::table('residential_complexes')->where('id', $r->complexId)->lockForUpdate()->first(['id']);
            $caso = ComplexCase::create([
                'complex_id' => $r->complexId, 'complex_unit_id' => $r->unidadId, 'user_id' => $quien,
                'code' => $this->siguienteCodigo($r->complexId), 'type' => $datos['type'],
                'subject' => trim((string) $datos['subject']), 'description' => trim((string) $datos['description']),
                'status' => ComplexCase::RECIBIDO,
            ]);
            $this->fotos->guardar(FotosDeCasos::DEL_CONJUNTO, $caso->id, $fotos, $quien);
            $this->avisarAlAdministrador($caso, "Un vecino escribió a la administración: {$caso->code}.");

            return $caso;
        });
    }

    /** @return list<array<string, mixed>> */
    public function delVecino(int $complexId, int $quien): array
    {
        return ComplexCase::where('complex_id', $complexId)->where('user_id', $quien)->orderByDesc('id')->limit(50)->get()
            ->map(fn (ComplexCase $c) => self::resumen($c))->values()->all();
    }

    /** @return array<string, mixed> */
    public function conversacion(ComplexCase $caso): array
    {
        return [
            'photos' => $this->fotos->de(FotosDeCasos::DEL_CONJUNTO, $caso->id),
            'messages' => $caso->mensajes()->get()->map(fn ($m) => [
                'id' => $m->id, 'from_admin' => $m->from_admin, 'body' => $m->body, 'created_at' => $m->created_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function escribeElVecino(int $complexId, int $id, int $quien, string $texto): ?ComplexCase
    {
        return DB::transaction(function () use ($complexId, $id, $quien, $texto) {
            $caso = ComplexCase::where('complex_id', $complexId)->where('user_id', $quien)->whereKey($id)->lockForUpdate()->first();
            if (! $caso) {
                return null;
            }
            if ($caso->status === ComplexCase::CERRADO) {
                throw new DomainException('Este caso ya se cerró. Si sigue pasando, escribe uno nuevo.');
            }
            $caso->mensajes()->create(['user_id' => $quien, 'from_admin' => false, 'body' => trim($texto)]);
            // Contestar uno resuelto es decir que no quedó resuelto.
            if ($caso->status === ComplexCase::RESUELTO) {
                $caso->update(['status' => ComplexCase::EN_GESTION, 'closed_at' => null]);
            }
            $this->avisarAlAdministrador($caso, "El vecino respondió en el caso {$caso->code}.");

            return $caso;
        });
    }

    public function respondeLaAdministracion(int $complexId, int $id, int $quien, string $texto, ?string $estado): ?ComplexCase
    {
        return DB::transaction(function () use ($complexId, $id, $quien, $texto, $estado) {
            $caso = $this->deSuConjunto($complexId, $id);
            if (! $caso) {
                return null;
            }
            if ($caso->status === ComplexCase::CERRADO) {
                throw new DomainException('Este caso está cerrado. Ábrelo otra vez para responder.');
            }
            $caso->mensajes()->create(['user_id' => $quien, 'from_admin' => true, 'body' => trim($texto)]);
            $this->mover($caso, $estado ?? ComplexCase::EN_GESTION, now());
            $this->avisarAlVecino($caso, "La administración respondió tu caso {$caso->code}.");

            return $caso;
        });
    }

    public function cambiarEstado(int $complexId, int $id, string $estado): ?ComplexCase
    {
        return DB::transaction(function () use ($complexId, $id, $estado) {
            $caso = $this->deSuConjunto($complexId, $id);
            if (! $caso || $caso->status === $estado) {
                return $caso;
            }
            if ($caso->answered_at === null && $estado !== ComplexCase::EN_GESTION) {
                throw new DomainException('Respóndele al vecino antes de darlo por resuelto.');
            }
            $this->mover($caso, $estado, $caso->answered_at);
            $this->avisarAlVecino($caso, match ($estado) {
                ComplexCase::RESUELTO => "Tu caso {$caso->code} quedó resuelto. Si no es así, responde y se abre otra vez.",
                ComplexCase::CERRADO => "Tu caso {$caso->code} se cerró.",
                default => "La administración está revisando tu caso {$caso->code}.",
            });

            return $caso;
        });
    }

    /** @param  array<string, mixed>  $f */
    public function bandeja(int $complexId, array $f): Builder
    {
        return DB::table('complex_cases as c')
            ->join('complex_units as u', 'u.id', '=', 'c.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->leftJoin('users as q', 'q.id', '=', 'c.user_id')
            ->where('c.complex_id', $complexId)
            ->when($f['tipo'] ?? null, fn ($w, $x) => $w->where('c.type', $x))
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->when(trim((string) ($f['busca'] ?? '')), function ($w, $texto) {
                $como = '%'.Like::escape($texto).'%';
                $w->where(fn ($o) => collect(['c.code', 'c.subject', 'q.name'])
                    ->each(fn ($col) => $o->orWhereRaw("{$col} ILIKE ? ESCAPE '".Like::ESCAPE."'", [$como])));
            });
    }

    /** @return array<string, int> */
    public function cifras(Builder $bandeja): array
    {
        $por = (clone $bandeja)->groupBy('c.status')->selectRaw('c.status, count(*) as n')->pluck('n', 'status');

        return collect(ComplexCase::ESTADOS)->mapWithKeys(fn ($e) => [$e => (int) ($por[$e] ?? 0)])->all();
    }

    /** @return list<array<string, mixed>> */
    public function filas(Builder $bandeja): array
    {
        // Lo que espera respuesta va primero, y dentro de eso lo más viejo.
        return $bandeja->orderByRaw("CASE c.status WHEN 'recibido' THEN 0 WHEN 'en_gestion' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE WHEN c.status IN ('recibido', 'en_gestion') THEN c.created_at END")->orderByDesc('c.id')
            ->get(['c.id', 'c.code', 'c.type', 'c.subject', 'c.description', 'c.status', 'c.created_at', 'c.answered_at',
                't.code as tower', 'u.unit_code', 'q.name as resident',
                DB::raw('(SELECT m.from_admin FROM complex_case_messages m WHERE m.case_id = c.id ORDER BY m.id DESC LIMIT 1) as ultimo_admin'),
            ])
            ->map(fn ($c) => [
                'id' => (int) $c->id, 'code' => $c->code, 'type' => $c->type, 'subject' => $c->subject, 'description' => $c->description,
                'status' => $c->status, 'tower' => $c->tower, 'apartment' => $c->unit_code, 'resident' => $c->resident,
                'created_at' => Carbon::parse($c->created_at)->toIso8601String(),
                // Le toca a la administración: nadie ha respondido o el vecino escribió de último.
                'waiting' => in_array($c->status, [ComplexCase::RECIBIDO, ComplexCase::EN_GESTION], true) && ! $c->ultimo_admin,
            ])->values()->all();
    }

    // Comando diario: los mensajes se van con el caso; las fotos ya se fueron a los 90 días.
    public function podar(): int
    {
        return ComplexCase::whereIn('status', [ComplexCase::RESUELTO, ComplexCase::CERRADO])
            ->where('closed_at', '<', now()->subYears(self::ANIOS_CERRADO))->toBase()->delete();
    }

    /** @return array<string, mixed> */
    public static function resumen(ComplexCase $c): array
    {
        return [
            'id' => $c->id, 'code' => $c->code, 'type' => $c->type, 'subject' => $c->subject, 'description' => $c->description,
            'status' => $c->status, 'created_at' => $c->created_at->toIso8601String(),
        ];
    }

    private function deSuConjunto(int $complexId, int $id): ?ComplexCase
    {
        return ComplexCase::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
    }

    private function mover(ComplexCase $caso, string $estado, ?Carbon $respondido): void
    {
        $terminado = in_array($estado, [ComplexCase::RESUELTO, ComplexCase::CERRADO], true);
        $caso->update(['status' => $estado, 'answered_at' => $caso->answered_at ?? $respondido, 'closed_at' => $terminado ? now() : null]);
    }

    private function siguienteCodigo(int $complexId): string
    {
        $prefijo = 'ADM-'.now()->year.'-';
        $ultimo = (string) ComplexCase::where('complex_id', $complexId)->where('code', 'like', "{$prefijo}%")
            ->orderByRaw('length(code) desc')->orderByDesc('code')->value('code');

        return $prefijo.str_pad((string) ((int) substr($ultimo, strlen($prefijo)) + 1), 4, '0', STR_PAD_LEFT);
    }

    private function avisarAlVecino(ComplexCase $caso, string $mensaje): void
    {
        // Si ya no vive ahí no puede abrirlo: el aviso no lo llevaría a nada.
        if ($caso->user_id !== null && in_array($caso->user_id, VecinosDelConjunto::de($caso->complex_id), true)) {
            AvisarAlConjunto::dispatch([$caso->user_id], 'caso_del_conjunto', $mensaje, self::datos($caso))->afterCommit();
        }
    }

    private function avisarAlAdministrador(ComplexCase $caso, string $mensaje): void
    {
        $administradores = ComplexStaff::administradoresDe($caso->complex_id);
        if ($administradores !== []) {
            AvisarAlConjunto::dispatch($administradores, 'caso_por_responder', $mensaje, self::datos($caso))->afterCommit();
        }
    }

    /** @return array<string, int> */
    private static function datos(ComplexCase $caso): array
    {
        return ['complex_id' => $caso->complex_id, 'case_id' => $caso->id];
    }
}
