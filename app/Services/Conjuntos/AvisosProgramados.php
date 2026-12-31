<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexNoticeSetting;
use App\Models\Conjunto\ComplexScheduledNotice;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Los comunicados que la administración deja listos para que salgan solos en la cartelera.
final class AvisosProgramados
{
    public const TOPE_EN_PIE = 30;

    // Un aviso de una sola vez que se quedó esperando más que esto ya no le sirve a nadie.
    private const DIAS_DE_ESPERA = 2;

    public function __construct(private readonly CarteleraDelConjunto $cartelera, private readonly ModulosDelConjunto $modulos) {}

    /** @return Collection<int, ComplexScheduledNotice> */
    public function lista(int $complexId): Collection
    {
        return ComplexScheduledNotice::where('complex_id', $complexId)->where('status', '<>', ComplexScheduledNotice::CANCELADO)
            ->orderByRaw("CASE status WHEN 'activo' THEN 0 WHEN 'pausado' THEN 1 ELSE 2 END")->orderBy('next_at')->limit(100)->get();
    }

    /** @param array<string, mixed> $datos */
    public function programar(int $complexId, int $quien, array $datos): ComplexScheduledNotice
    {
        $enPie = ComplexScheduledNotice::where('complex_id', $complexId)->whereIn('status', ComplexScheduledNotice::EN_PIE)->count();
        if ($enPie >= self::TOPE_EN_PIE) {
            throw new DomainException('Ya hay '.self::TOPE_EN_PIE.' avisos programados. Cancela alguno para agregar otro.');
        }

        return ComplexScheduledNotice::create($this->campos($complexId, $datos) + ['complex_id' => $complexId, 'created_by' => $quien]);
    }

    /** @param array<string, mixed> $datos */
    public function cambiar(int $complexId, int $id, array $datos): ?ComplexScheduledNotice
    {
        return $this->conCandado($complexId, $id, function (ComplexScheduledNotice $a) use ($complexId, $datos) {
            $a->update($this->campos($complexId, $datos) + ['last_note' => null]);
        });
    }

    public function pausar(int $complexId, int $id): ?ComplexScheduledNotice
    {
        return $this->conCandado($complexId, $id, fn ($a) => $a->update(['status' => ComplexScheduledNotice::PAUSADO]));
    }

    public function reanudar(int $complexId, int $id): ?ComplexScheduledNotice
    {
        return $this->conCandado($complexId, $id, function (ComplexScheduledNotice $a) {
            $toca = $this->local($a->due_at);
            if ($toca->isPast()) {
                $toca = $this->siguiente($a) ?? throw new DomainException('Su fecha ya pasó. Cámbiala para volver a activarlo.');
            }
            $a->update(['status' => ComplexScheduledNotice::ACTIVO, 'due_at' => $toca, 'next_at' => $toca, 'last_note' => null]);
        });
    }

    public function cancelar(int $complexId, int $id): ?ComplexScheduledNotice
    {
        return $this->conCandado($complexId, $id, fn ($a) => $a->update(['status' => ComplexScheduledNotice::CANCELADO]));
    }

    // Lo llama el comando de cada cinco minutos. Devuelve cuántos se publicaron.
    public function enviar(): int
    {
        $enviados = 0;
        $ids = ComplexScheduledNotice::where('status', ComplexScheduledNotice::ACTIVO)->where('next_at', '<=', now())->orderBy('next_at')->pluck('id');
        foreach ($ids as $id) {
            try {
                $enviados += DB::transaction(fn () => $this->enviarUno((int) $id)) ? 1 : 0;
            } catch (\Throwable $e) {
                // Uno roto no puede dejar sin salir a los demás conjuntos.
                report($e);
            }
        }

        return $enviados;
    }

    private function enviarUno(int $id): bool
    {
        // Otra vuelta del comando pudo tomarlo ya: se salta en vez de esperar.
        $a = ComplexScheduledNotice::whereKey($id)->where('status', ComplexScheduledNotice::ACTIVO)
            ->where('next_at', '<=', now())->lock('for update skip locked')->first();
        if ($a === null) {
            return false;
        }
        if (! $this->modulos->prendido($a->complex_id, ModulosDelConjunto::CARTELERA)) {
            $this->siYaNoSirve($a, 'No salió: la cartelera está apagada.');

            return false;
        }
        if (! ComplexNoticeSetting::de($a->complex_id)->deja($this->ahora())) {
            return false;
        }
        if ($this->siYaNoSirve($a, 'No salió a tiempo.')) {
            return false;
        }

        try {
            $this->cartelera->publicar($a->complex_id, $a->created_by, [
                'title' => $a->title, 'body' => $a->body, 'tower' => $a->tower_code, 'audience' => $a->audience,
                'is_important' => $a->is_important, 'ends_at' => $a->lasts_days ? now()->addDays($a->lasts_days) : null,
            ]);
        } catch (RuntimeException) {
            // El tope diario de comunicados: se corre un día, sin mover la fecha que le toca.
            $a->update(['next_at' => $this->local($a->next_at)->addDay(), 'last_note' => 'Se corrió un día: ya se había llegado al tope de comunicados.']);

            return false;
        }

        $sigue = $this->siguiente($a);
        $a->update(['last_sent_at' => now(), 'last_note' => null] + ($sigue
            ? ['due_at' => $sigue, 'next_at' => $sigue] : ['status' => ComplexScheduledNotice::TERMINADO]));

        return true;
    }

    // Con la cartelera apagada días enteros, al prenderla no debe salir todo lo atrasado junto.
    private function siYaNoSirve(ComplexScheduledNotice $a, string $nota): bool
    {
        if ($a->due_at->greaterThan(now()->subDays(self::DIAS_DE_ESPERA))) {
            return false;
        }
        $sigue = $this->siguiente($a);
        $a->update(['last_note' => $nota] + ($sigue
            ? ['due_at' => $sigue, 'next_at' => $sigue] : ['status' => ComplexScheduledNotice::TERMINADO]));

        return true;
    }

    // La próxima vez que le toca después de ahora; nulo si no hay más.
    private function siguiente(ComplexScheduledNotice $a): ?CarbonImmutable
    {
        if ($a->frequency === ComplexScheduledNotice::UNA_VEZ) {
            return null;
        }
        $toca = $this->local($a->due_at);
        do {
            $toca = $a->frequency === ComplexScheduledNotice::SEMANAL ? $toca->addWeek() : self::elMesQueSigue($toca, $a->day_of_month);
        } while ($toca->isPast());

        return $a->ends_on !== null && $toca->toDateString() > $a->ends_on->toDateString() ? null : $toca;
    }

    // Programado para el 31, en los meses cortos sale el último día y después vuelve al 31.
    private static function elMesQueSigue(CarbonImmutable $toca, int $dia): CarbonImmutable
    {
        $mes = $toca->startOfMonth()->addMonth();

        return $mes->setDay(min($dia, $mes->daysInMonth))->setTimeFrom($toca);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function campos(int $complexId, array $datos): array
    {
        $sale = CarbonImmutable::createFromFormat('!Y-m-d H:i', $datos['date'].' '.$datos['time'], self::zona());
        if (! $sale || $sale->isPast()) {
            throw new DomainException('Escoge una hora que no haya pasado.');
        }
        $horario = ComplexNoticeSetting::de($complexId);
        if (! $horario->deja($sale)) {
            $h = $horario->paraElPanel();
            throw new DomainException("Los avisos de tu conjunto salen entre las {$h['sends_from']} y las {$h['sends_until']}. Cámbialo en Configuración o escoge otra hora.");
        }
        $repite = $datos['frequency'] !== ComplexScheduledNotice::UNA_VEZ;
        $torre = trim((string) ($datos['tower'] ?? ''));

        return [
            'title' => trim((string) $datos['title']), 'body' => trim((string) $datos['body']),
            'audience' => $datos['audience'] ?? CarteleraDelConjunto::TODOS,
            'tower_code' => $torre !== '' ? UnidadDelConjunto::codigoDeTorre($torre) : null,
            'is_important' => (bool) ($datos['is_important'] ?? false),
            'frequency' => $datos['frequency'], 'day_of_month' => $sale->day, 'lasts_days' => $datos['lasts_days'] ?? null,
            'due_at' => $sale, 'next_at' => $sale, 'ends_on' => $repite ? ($datos['ends_on'] ?? null) : null,
        ];
    }

    private function conCandado(int $complexId, int $id, callable $hacer): ?ComplexScheduledNotice
    {
        return DB::transaction(function () use ($complexId, $id, $hacer) {
            $a = ComplexScheduledNotice::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($a === null) {
                return null;
            }
            if (! in_array($a->status, ComplexScheduledNotice::EN_PIE, true)) {
                throw new DomainException('Ese aviso ya terminó. Programa uno nuevo.');
            }
            $hacer($a);

            return $a;
        });
    }

    /** @return array<string, mixed> */
    public static function paraElPanel(ComplexScheduledNotice $a): array
    {
        return [
            'id' => $a->id, 'title' => $a->title, 'body' => $a->body, 'audience' => $a->audience, 'tower' => $a->tower_code,
            'is_important' => $a->is_important, 'frequency' => $a->frequency, 'lasts_days' => $a->lasts_days,
            'next_at' => $a->next_at->toIso8601String(), 'ends_on' => $a->ends_on?->toDateString(), 'status' => $a->status,
            'last_sent_at' => $a->last_sent_at?->toIso8601String(), 'last_note' => $a->last_note,
        ];
    }

    private function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now(self::zona());
    }

    private function local(\DateTimeInterface $hora): CarbonImmutable
    {
        return CarbonImmutable::instance($hora)->setTimezone(self::zona());
    }

    private static function zona(): string
    {
        return (string) config('app.timezone');
    }
}
