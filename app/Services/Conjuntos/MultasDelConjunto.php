<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCharge;
use App\Models\Conjunto\ComplexFine;
use App\Models\Conjunto\ComplexFineSetting;
use App\Models\Conjunto\ComplexIncident;
use App\Models\Conjunto\ComplexStaff;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Avisar, oír, decidir, apelar y cobrar, en ese orden. El sistema solo anota lo decidido.
final class MultasDelConjunto
{
    // Ley 675 de 2001, artículo 59: cada multa, hasta dos cuotas del mes.
    private const CUOTAS_DE_TOPE = 2;

    public function __construct(private readonly CobrosDelConjunto $cobros, private readonly CuotasDelConjunto $cuotas, private readonly CarteraDelConjunto $cartera) {}

    /** @param  array{is_on: bool, answer_days: int, appeal_days: int}  $datos */
    public function guardarAjustes(int $complexId, array $datos): ComplexFineSetting
    {
        $a = ComplexFineSetting::de($complexId)->fill($datos);
        $a->save();

        return $a;
    }

    // Sin este aviso no hay multa: el apartamento debe saber de qué se defiende.
    public function advertir(int $complexId, int $llamadoId, string $norma): ?ComplexIncident
    {
        return $this->conElLlamado($complexId, $llamadoId, function (ComplexIncident $l) use ($norma) {
            $a = ComplexFineSetting::de($l->complex_id);
            if (! $a->is_on) {
                throw new DomainException('Tu conjunto no tiene prendidas las multas. Préndelas en Ajustes.');
            }
            $this->queSigaAbierto($l);
            if ($l->fine_warned_at !== null) {
                throw new DomainException('Ya le avisaste que puede terminar en multa.');
            }
            // El día entero: vence a la medianoche, no a la hora en que se escribió.
            $l->update(['fine_rule' => $norma, 'fine_warned_at' => now(), 'fine_answer_until' => self::finDelDia($a->answer_days)]);
            $this->avisarAlApartamento($l, 'Un llamado de la administración necesita tu respuesta. Mira hasta cuándo puedes responder.');
        });
    }

    /** @param  array<string, mixed>  $datos */
    public function imponer(int $complexId, int $llamadoId, int $quien, array $datos): ?ComplexIncident
    {
        return $this->conElLlamado($complexId, $llamadoId, function (ComplexIncident $l) use ($quien, $datos) {
            $a = ComplexFineSetting::de($l->complex_id);
            if (! $a->is_on) {
                throw new DomainException('Tu conjunto no tiene prendidas las multas. Préndelas en Ajustes.');
            }
            $this->queSigaAbierto($l);
            if ($l->fine_warned_at === null) {
                throw new DomainException('Avísale primero al apartamento que esto puede terminar en multa.');
            }
            if ($this->de($l) !== null) {
                throw new DomainException('Este llamado ya tiene una multa.');
            }
            if ($l->fine_answer_until?->isFuture() && ! $this->respondioDespuesDelAviso($l)) {
                throw new DomainException('El apartamento puede responder hasta el '.self::dia($l->fine_answer_until).'. La multa se decide después.');
            }
            if ($datos['decided_on'] < self::enBogota($l->fine_warned_at)->toDateString()) {
                throw new DomainException('La decisión no puede ser anterior al aviso al apartamento.');
            }
            $cuota = $this->cuotas->cuotaDe($l->complex_id, $l->complex_unit_id);
            if ($cuota !== null && (float) $datos['amount'] > $cuota * self::CUOTAS_DE_TOPE) {
                throw new DomainException('La ley permite hasta dos cuotas del mes: $'.number_format($cuota * self::CUOTAS_DE_TOPE, 0, ',', '.').' para ese apartamento.');
            }
            ComplexFine::create([
                'complex_id' => $l->complex_id, 'incident_id' => $l->id, 'status' => ComplexFine::IMPUESTA, 'amount' => $datos['amount'], 'first_amount' => $datos['amount'],
                'reason' => $datos['reason'], 'decided_by' => $datos['decided_by'], 'decided_on' => $datos['decided_on'], 'minutes' => $datos['minutes'],
                'appeal_until' => self::finDelDia($a->appeal_days), 'created_by' => $quien,
            ]);
            $this->avisarAlApartamento($l, "Hay una decisión sobre el llamado {$l->code}. Léela y mira hasta cuándo puedes apelar.");
        });
    }

    // Los argumentos van en la conversación: ahí se borran si la persona cierra su cuenta.
    public function apelar(MiResidencia $r, ComplexIncident $l, int $quien, string $texto): void
    {
        DB::transaction(function () use ($r, $l, $quien, $texto) {
            $m = ComplexFine::where('incident_id', $l->id)->where('status', '<>', ComplexFine::ANULADA)->lockForUpdate()->first();
            if ($m === null || ! $m->seApela()) {
                throw new DomainException(match (true) {
                    $m === null => 'Este llamado no tiene una multa.',
                    $m->status === ComplexFine::APELADA => 'Tu apartamento ya apeló. La administración la está revisando.',
                    default => 'El plazo para apelar ya terminó.',
                });
            }
            $l->mensajes()->create(['user_id' => $quien, 'from_admin' => false, 'body' => "Apelación: {$texto}"]);
            $m->update(['status' => ComplexFine::APELADA, 'appealed_at' => now()]);
            if ($l->status === ComplexIncident::ENVIADO) {
                $l->update(['status' => ComplexIncident::RESPONDIDO, 'answered_at' => now()]);
            }
            AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($r->complexId), 'convivencia_respondida',
                "El apartamento {$r->apartamento} de la torre {$r->torre} apeló la multa del llamado {$l->code}.", self::datos($l))->afterCommit();
        });
    }

    /** @param  array<string, mixed>  $datos */
    public function resolver(int $complexId, int $llamadoId, array $datos): ?ComplexIncident
    {
        return $this->conElLlamado($complexId, $llamadoId, function (ComplexIncident $l) use ($datos) {
            $m = $this->de($l);
            if ($m?->status !== ComplexFine::APELADA) {
                throw new DomainException('Esa multa no tiene una apelación por resolver.');
            }
            $m->fill(['appeal_answer' => $datos['answer'], 'appeal_minutes' => $datos['minutes']]);
            if ($datos['decision'] === 'revocar') {
                $m->fill(['status' => ComplexFine::REVOCADA, 'finished_at' => now()])->save();
                $this->cerrar($l, 'La multa se revocó. '.$datos['answer']);
                $this->avisarAlApartamento($l, "Resolvieron tu apelación del llamado {$l->code}. Mira la respuesta.");

                return;
            }
            if ($datos['decision'] === 'reducir') {
                // Apelar nunca puede salir peor.
                if ((float) $datos['amount'] >= (float) $m->amount) {
                    throw new DomainException('Al reducirla, el valor tiene que ser menor que el de antes.');
                }
                $m->amount = $datos['amount'];
            }
            $this->dejarEnFirme($m, $l);
        });
    }

    // Se escribió mal o al apartamento que no era. Si ya se había cobrado, el cobro también se anula.
    public function anular(int $complexId, int $llamadoId, string $motivo): ?ComplexIncident
    {
        return $this->conElLlamado($complexId, $llamadoId, function (ComplexIncident $l) use ($motivo) {
            $m = $this->de($l);
            if ($m === null || $m->status === ComplexFine::REVOCADA) {
                throw new DomainException('Este llamado no tiene una multa vigente.');
            }
            ComplexCharge::whereKey($m->charge_id)->whereNull('voided_at')->first()?->update(['voided_at' => now(), 'void_reason' => $motivo]);
            $m->update(['status' => ComplexFine::ANULADA, 'void_reason' => $motivo, 'finished_at' => now()]);
            $this->avisarAlApartamento($l, "La administración anuló la multa del llamado {$l->code}.");
        });
    }

    // Lo llama el comando: nadie apeló a tiempo.
    public function enFirmeLasVencidas(int $complexId): int
    {
        $ids = ComplexFine::where('complex_id', $complexId)->where('status', ComplexFine::IMPUESTA)->where('appeal_until', '<', now())->orderBy('id')->pluck('incident_id');
        foreach ($ids as $id) {
            $this->conElLlamado($complexId, (int) $id, function (ComplexIncident $l) {
                $m = $this->de($l);
                if ($m?->status === ComplexFine::IMPUESTA && $m->appeal_until->isPast()) {
                    $this->dejarEnFirme($m, $l);
                }
            });
        }

        return $ids->count();
    }

    public function de(ComplexIncident $l): ?ComplexFine
    {
        return ComplexFine::where('incident_id', $l->id)->where('status', '<>', ComplexFine::ANULADA)->first();
    }

    // La última, aunque la hayan anulado: el vecino ve qué pasó con ella.
    /** @return array<string, mixed>|null */
    public function ficha(ComplexIncident $l): ?array
    {
        return ComplexFine::where('incident_id', $l->id)->orderByDesc('id')->first()?->ficha();
    }

    private function dejarEnFirme(ComplexFine $m, ComplexIncident $l): void
    {
        if (! $this->cartera->laRetiraron($l->complex_id)) {
            $this->cartera->queHayaCorte($l->complex_id, null, self::enBogota(now())->subDay()->toDateString());
        }
        $cobro = $this->cobros->multa($l->complex_id, $l->complex_unit_id, "Multa {$l->code}", (float) $m->amount);
        $m->fill(['status' => ComplexFine::EN_FIRME, 'charge_id' => $cobro->id, 'finished_at' => now()])->save();
        $this->cerrar($l, 'Terminó en multa.');
        $this->avisarAlApartamento($l, "La decisión del llamado {$l->code} quedó en firme.");
    }

    private function cerrar(ComplexIncident $l, string $como): void
    {
        $l->update(['status' => ComplexIncident::CERRADO, 'resolution' => mb_substr($como, 0, 2000), 'closed_at' => now()]);
    }

    private function respondioDespuesDelAviso(ComplexIncident $l): bool
    {
        return $l->mensajes()->where('from_admin', false)->where('created_at', '>=', $l->fine_warned_at)->exists();
    }

    private function queSigaAbierto(ComplexIncident $l): void
    {
        if (! in_array($l->status, ComplexIncident::ABIERTOS, true)) {
            throw new DomainException('Este llamado ya terminó.');
        }
    }

    /** @param  callable(ComplexIncident): void  $hacer */
    private function conElLlamado(int $complexId, int $id, callable $hacer): ?ComplexIncident
    {
        return DB::transaction(function () use ($complexId, $id, $hacer) {
            DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
            $l = ComplexIncident::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($l !== null) {
                $hacer($l);
            }

            return $l;
        });
    }

    // Ni la palabra multa ni el valor: sale en la pantalla bloqueada de cualquiera de la casa.
    private function avisarAlApartamento(ComplexIncident $l, string $mensaje): void
    {
        $vecinos = VecinosDelConjunto::deLaUnidad($l->complex_id, $l->complex_unit_id, $l->created_at);
        if ($vecinos !== []) {
            AvisarAlConjunto::dispatch($vecinos, 'convivencia', $mensaje, self::datos($l))->afterCommit();
        }
    }

    /** @return array{complex_id: int, incident_id: int} */
    private static function datos(ComplexIncident $l): array
    {
        return ['complex_id' => $l->complex_id, 'incident_id' => $l->id];
    }

    private static function finDelDia(int $dias): Carbon
    {
        return self::enBogota(now())->addDays($dias)->endOfDay();
    }

    private static function enBogota(Carbon $f): Carbon
    {
        return $f->copy()->setTimezone((string) config('app.timezone'));
    }

    private static function dia(Carbon $f): string
    {
        return self::enBogota($f)->format('d/m/Y');
    }
}
