<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAssembly;
use App\Models\Conjunto\ComplexAssemblyQuestion as Votacion;
use DomainException;
use Illuminate\Support\Facades\DB;

// Un voto por apartamento y no se cambia. Nada dice cómo va mientras está abierta.
final class VotacionesDeLaAsamblea
{
    /** @param  array<string, mixed>  $datos */
    public function crear(int $complexId, int $asamblea, int $quien, array $datos): ?Votacion
    {
        return $this->enLaAsamblea($complexId, $asamblea, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO],
            fn () => Votacion::create(self::limpios($datos) + ['assembly_id' => $asamblea, 'created_by' => $quien]));
    }

    /** @param  array<string, mixed>  $datos */
    public function corregir(int $complexId, int $asamblea, int $id, array $datos): ?Votacion
    {
        return $this->con($complexId, $asamblea, $id, [Votacion::BORRADOR], fn (Votacion $v) => $v->update(self::limpios($datos)));
    }

    public function abrir(int $complexId, int $asamblea, int $id): ?Votacion
    {
        return $this->con($complexId, $asamblea, $id, [Votacion::BORRADOR], function (Votacion $v, ComplexAssembly $a) {
            AsambleaDelConjunto::queEste($a, [ComplexAssembly::EN_CURSO]);
            $quorum = AsambleaDelConjunto::quorum($a);
            if (! ($quorum['hay'] ?? false)) {
                throw new DomainException('Aún no hay quórum. Sin quórum no se puede votar.');
            }
            if (Votacion::where('assembly_id', $a->id)->where('status', Votacion::ABIERTA)->exists()) {
                throw new DomainException('Ya hay una votación abierta. Ciérrala primero.');
            }
            DB::table('complex_assembly_tallies')->insert(array_map(fn ($i) => ['question_id' => $v->id, 'option_index' => $i], array_keys($v->options)));
            $v->update(['status' => Votacion::ABIERTA, 'opened_at' => now()]);
            AvisarAlConjunto::dispatch(AsambleaDelConjunto::losQueParticipan($a), 'votacion_abierta', "Se abrió una votación en «{$a->title}».",
                ['complex_id' => $a->complex_id, 'assembly_id' => $a->id])->afterCommit();
        });
    }

    public function cerrar(int $complexId, int $asamblea, int $id): ?Votacion
    {
        return $this->con($complexId, $asamblea, $id, [Votacion::ABIERTA],
            fn (Votacion $v) => $v->update(['status' => Votacion::CERRADA, 'closed_at' => now(), 'result' => $this->contar($v)]));
    }

    // Se preguntó mal: queda en el acta como anulada, con su motivo, y se hace otra.
    public function anular(int $complexId, int $asamblea, int $id, string $motivo): ?Votacion
    {
        return $this->con($complexId, $asamblea, $id, [Votacion::BORRADOR, Votacion::ABIERTA, Votacion::CERRADA], function (Votacion $v, ComplexAssembly $a) use ($motivo) {
            AsambleaDelConjunto::queEste($a, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO]);
            $v->update(['status' => Votacion::ANULADA, 'void_reason' => $motivo, 'result' => null, 'closed_at' => $v->closed_at ?? now()]);
        });
    }

    // La administración anota el voto de quien está en la sala sin la app. En una secreta, no.
    public function anotar(int $complexId, int $asamblea, int $id, int $quien, int $unidad, int $opcion): ?bool
    {
        if (! ComplexAssembly::where('complex_id', $complexId)->whereKey($asamblea)->exists()) {
            return null;
        }

        return $this->votar($asamblea, $id, $unidad, $opcion, $quien, true);
    }

    public function votar(int $asamblea, int $id, int $unidad, int $opcion, int $quien, bool $enLaMesa = false): ?bool
    {
        return DB::transaction(function () use ($asamblea, $id, $unidad, $opcion, $quien, $enLaMesa) {
            // Compartido: votan muchos a la vez, pero cerrar espera a los que ya entraron.
            $v = Votacion::where('assembly_id', $asamblea)->whereKey($id)->sharedLock()->first();
            if ($v === null) {
                return null;
            }
            if ($v->status !== Votacion::ABIERTA) {
                throw new DomainException('Esa votación ya no está abierta.');
            }
            if ($enLaMesa && $v->is_secret) {
                throw new DomainException('Es secreta: cada quien vota desde su app.');
            }
            if (! array_key_exists($opcion, $v->options)) {
                throw new DomainException('Escoge una de las opciones.');
            }
            $apto = DB::table('complex_assembly_units')->where('assembly_id', $asamblea)->where('complex_unit_id', $unidad)->whereNotNull('coefficient')->first();
            if ($apto === null || $apto->present_at === null || $apto->left_at !== null) {
                throw new DomainException($enLaMesa ? 'Ese apartamento no está marcado como presente.' : 'Marca primero que llegaste a la asamblea.');
            }
            if (! $apto->may_vote) {
                throw new DomainException('Ese apartamento no vota en esta asamblea. Habla con la administración.');
            }
            // La llave de la tabla decide: del dueño y su apoderado solo entra el primero.
            $entro = DB::table('complex_assembly_votes')->insertOrIgnore([
                'question_id' => $v->id, 'complex_unit_id' => $unidad, 'is_secret' => $v->is_secret, 'option_index' => $v->is_secret ? null : $opcion,
                'cast_by' => $quien, 'from_office' => $enLaMesa, 'voted_at' => now(),
            ]);
            if ($entro === 0) {
                throw new DomainException('Ese apartamento ya votó. El voto no se cambia.');
            }
            DB::table('complex_assembly_tallies')->where('question_id', $v->id)->where('option_index', $opcion)
                ->update(['votes' => DB::raw('votes + 1'), 'weight' => DB::raw('weight + '.(float) $apto->coefficient)]);

            return true;
        });
    }

    /** @return array<string, mixed> */
    public function ficha(Votacion $v): array
    {
        return [
            'id' => $v->id, 'text' => $v->text, 'kind' => $v->kind, 'options' => $v->options, 'basis' => $v->basis, 'is_secret' => $v->is_secret,
            'threshold' => (float) $v->threshold, 'threshold_of' => $v->threshold_of, 'status' => $v->status, 'void_reason' => $v->void_reason, 'result' => $v->result,
            // Cuántos, no cómo: una suma a medias influye en quien falta.
            'votaron' => $v->status === Votacion::BORRADOR ? 0 : DB::table('complex_assembly_votes')->where('question_id', $v->id)->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function contar(Votacion $v): array
    {
        $porPeso = $v->basis === Votacion::POR_COEFICIENTE;
        $sumas = DB::table('complex_assembly_tallies')->where('question_id', $v->id)->orderBy('option_index')->get();
        // Quien votó y se fue cuenta: si no, los votos podrían pasar del 100 %.
        $base = DB::table('complex_assembly_units as x')->where('x.assembly_id', $v->assembly_id)->whereNotNull('x.coefficient')
            ->when($v->threshold_of === Votacion::DE_LOS_PRESENTES, fn ($q) => $q->where('x.may_vote', true)
                ->where(fn ($w) => $w->where(fn ($p) => $p->whereNotNull('x.present_at')->whereNull('x.left_at'))
                    ->orWhereExists(fn ($e) => $e->from('complex_assembly_votes as y')->whereColumn('y.complex_unit_id', 'x.complex_unit_id')->where('y.question_id', $v->id))))
            ->selectRaw('count(*) as n, coalesce(sum(x.coefficient), 0) as peso')->first();
        $todo = $porPeso ? (float) $base->peso : (float) $base->n;
        $opciones = $sumas->map(fn ($s) => [
            'option' => $v->options[(int) $s->option_index], 'votes' => (int) $s->votes, 'weight' => (float) $s->weight,
            'percent' => AsambleaDelConjunto::porcentaje($porPeso ? (float) $s->weight : (float) $s->votes, $todo),
        ])->all();
        $mejor = max(array_column($opciones, 'percent'));
        $ganan = array_values(array_filter($opciones, fn ($o) => $o['percent'] === $mejor && $mejor > 0));
        $pide = (float) $v->threshold;

        return [
            'opciones' => $opciones, 'votaron' => array_sum(array_column($opciones, 'votes')), 'podian' => (int) $base->n,
            'aprobada' => $v->kind === Votacion::SI_NO ? AsambleaDelConjunto::alcanza($opciones[0]['percent'], $pide) : null,
            // Un empate, o no llegar al porcentaje, no tiene ganadora.
            'ganadora' => $v->kind === Votacion::OPCIONES && count($ganan) === 1 && AsambleaDelConjunto::alcanza($mejor, $pide) ? $ganan[0]['option'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private static function limpios(array $datos): array
    {
        $datos['options'] = $datos['kind'] === Votacion::SI_NO ? Votacion::DE_SI_NO : array_values(array_map(trim(...), $datos['options']));

        return $datos;
    }

    /**
     * @template T
     *
     * @param  list<string>  $estados
     * @param  callable(ComplexAssembly): T  $hacer
     * @return T|null
     */
    private function enLaAsamblea(int $complexId, int $asamblea, array $estados, callable $hacer): mixed
    {
        return DB::transaction(function () use ($complexId, $asamblea, $estados, $hacer) {
            $a = ComplexAssembly::where('complex_id', $complexId)->whereKey($asamblea)->lockForUpdate()->first();
            if ($a === null) {
                return null;
            }
            AsambleaDelConjunto::queEste($a, $estados);

            return $hacer($a);
        });
    }

    /**
     * @param  list<string>  $estados
     * @param  callable(Votacion, ComplexAssembly): mixed  $hacer
     */
    private function con(int $complexId, int $asamblea, int $id, array $estados, callable $hacer): ?Votacion
    {
        return $this->enLaAsamblea($complexId, $asamblea, [ComplexAssembly::CITADA, ComplexAssembly::EN_CURSO], function (ComplexAssembly $a) use ($id, $estados, $hacer) {
            $v = Votacion::where('assembly_id', $a->id)->whereKey($id)->lockForUpdate()->first();
            if ($v === null) {
                return null;
            }
            if (! in_array($v->status, $estados, true)) {
                throw new DomainException("Esa votación está {$v->status}. Actualiza la página.");
            }
            $hacer($v, $a);

            return $v;
        });
    }
}
