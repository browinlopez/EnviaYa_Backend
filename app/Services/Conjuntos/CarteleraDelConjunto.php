<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAnnouncement;
use App\Services\Ajustes;
use App\Support\RastroEnAuditoria;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

// Cartelera del edificio: lo que publica el administrador llega a los vecinos confirmados.
final class CarteleraDelConjunto
{
    public const TOPE_DE_LISTA = 100;

    public const TIPO_DE_AVISO = 'comunicado_conjunto';

    public const TODOS = 'todos';

    public const PROPIETARIOS = 'propietarios';

    public const ARRENDATARIOS = 'arrendatarios';

    public const AUDIENCIAS = [self::TODOS, self::PROPIETARIOS, self::ARRENDATARIOS];

    /** @return Collection<int, ComplexAnnouncement> */
    public function lista(int $complexId): Collection
    {
        return ComplexAnnouncement::where('complex_id', $complexId)->orderByDesc('id')->limit(self::TOPE_DE_LISTA)->get();
    }

    // Lo suyo: de su torre y de propietarios o arrendatarios. Lo retirado no sale: se retiró por algo.
    /** @return list<array<string, mixed>> */
    public function paraElVecino(int $complexId, string $torre, int $unidadId): array
    {
        $suyas = [self::TODOS, VecinosDelConjunto::audienciaDe($unidadId)];

        return ComplexAnnouncement::where('complex_id', $complexId)->whereNull('withdrawn_at')
            ->where(fn ($q) => $q->whereNull('tower_code')->orWhere('tower_code', $torre))->whereIn('audience', $suyas)
            ->orderByDesc('id')->limit(self::TOPE_DE_LISTA)->get()
            ->map(fn ($c) => Arr::except(self::paraElPanel($c), ['recipients_count', 'withdrawn_at']))
            ->values()->all();
    }

    /** @param array<string, mixed> $datos */
    public function publicar(int $complexId, ?int $porQuien, array $datos): ComplexAnnouncement
    {
        // Tope diario: tres avisos al día ya cansan al vecino y empieza a silenciar la app entera.
        $tope = (int) Ajustes::valor('conjunto.comunicados_por_dia');
        $hoy = ComplexAnnouncement::where('complex_id', $complexId)->where('created_at', '>=', now()->startOfDay())->count();
        if ($tope > 0 && $hoy >= $tope) {
            throw new RuntimeException("Hoy ya se publicaron {$tope} comunicados. Mañana puedes publicar otro.");
        }

        $torre = isset($datos['tower']) && trim((string) $datos['tower']) !== ''
            ? UnidadDelConjunto::codigoDeTorre((string) $datos['tower']) : null;
        $audiencia = (string) ($datos['audience'] ?? self::TODOS);
        $vecinos = VecinosDelConjunto::deLaAudiencia($complexId, $audiencia, $torre);

        $comunicado = ComplexAnnouncement::create([
            'complex_id' => $complexId,
            'title' => trim((string) $datos['title']),
            'body' => trim((string) $datos['body']),
            'tower_code' => $torre,
            'audience' => $audiencia,
            'is_important' => (bool) ($datos['is_important'] ?? false),
            'ends_at' => $datos['ends_at'] ?? null,
            'recipients_count' => count($vecinos),
            'created_by' => $porQuien,
        ]);

        if ($vecinos !== []) {
            AvisarAlConjunto::dispatch($vecinos, self::TIPO_DE_AVISO, self::textoDelAviso($comunicado), [
                'complex_id' => $complexId, 'announcement_id' => (int) $comunicado->id,
            ])->afterCommit();
        }

        return $comunicado;
    }

    // Corrige el texto sin volver a avisar: a quién le llega y la torre no cambian.
    /** @param array<string, mixed> $datos */
    public function editar(int $complexId, int $id, int $porQuien, array $datos): ?ComplexAnnouncement
    {
        return DB::transaction(function () use ($complexId, $id, $porQuien, $datos) {
            $comunicado = ComplexAnnouncement::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($comunicado === null) {
                return null;
            }
            if ($comunicado->withdrawn_at !== null) {
                throw new RuntimeException('Ese comunicado ya se retiró: publica uno nuevo.');
            }

            $campos = ['title', 'body', 'is_important', 'ends_at'];
            $antes = Arr::only(self::paraElPanel($comunicado), $campos);
            $comunicado->fill([
                'title' => trim((string) $datos['title']),
                'body' => trim((string) $datos['body']),
                'is_important' => (bool) ($datos['is_important'] ?? $comunicado->is_important),
                'ends_at' => array_key_exists('ends_at', $datos) ? $datos['ends_at'] : $comunicado->ends_at,
            ]);
            if (! $comunicado->isDirty()) {
                return $comunicado;
            }

            $comunicado->forceFill(['edited_at' => now(), 'edited_by' => $porQuien])->save();
            // La campana de cada vecino muestra el texto nuevo; el push que ya sonó no se repite.
            DB::table('notifications')->where('type', self::TIPO_DE_AVISO)
                ->where('data->announcement_id', (string) $comunicado->id)
                ->update(['message' => self::textoDelAviso($comunicado)]);

            RastroEnAuditoria::anotar(ComplexAnnouncement::class, (int) $comunicado->id, 'comunicado_editado', $antes,
                Arr::only(self::paraElPanel($comunicado), $campos));

            return $comunicado;
        });
    }

    public function retirar(int $complexId, int $id, int $porQuien): ?ComplexAnnouncement
    {
        $comunicado = ComplexAnnouncement::where('complex_id', $complexId)->whereKey($id)->first();
        if ($comunicado && $comunicado->withdrawn_at === null) {
            $comunicado->update(['withdrawn_at' => now(), 'withdrawn_by' => $porQuien]);
        }

        return $comunicado;
    }

    private static function textoDelAviso(ComplexAnnouncement $c): string
    {
        return $c->title.': '.Str::limit($c->body, 140);
    }

    /** @return array<string, mixed> */
    public static function paraElPanel(ComplexAnnouncement $c): array
    {
        $vigente = $c->withdrawn_at === null && ($c->ends_at === null || $c->ends_at->isFuture());

        return [
            'id' => (int) $c->id, 'title' => $c->title, 'body' => $c->body, 'tower' => $c->tower_code, 'audience' => $c->audience ?? self::TODOS,
            'is_important' => $c->is_important, 'ends_at' => $c->ends_at?->toIso8601String(),
            'recipients_count' => $c->recipients_count, 'created_at' => $c->created_at?->toIso8601String(),
            'withdrawn_at' => $c->withdrawn_at?->toIso8601String(), 'vigente' => $vigente,
            'edited_at' => $c->edited_at?->toIso8601String(),
        ];
    }
}
