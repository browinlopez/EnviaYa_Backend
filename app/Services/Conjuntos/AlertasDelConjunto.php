<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexAssembly;
use App\Models\Conjunto\ComplexCase;
use App\Models\Conjunto\ComplexIncident;
use App\Models\Conjunto\ComplexMove;
use App\Models\Conjunto\ComplexNoticeSetting;
use App\Models\Conjunto\ComplexPackage;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Models\Conjunto\ComplexStaff;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

// Los recordatorios automáticos. Cada conjunto prende los que quiere y pone sus días y su hora.
final class AlertasDelConjunto
{
    public const ANTES = 'antes';

    public const DESPUES = 'despues';

    // Sus números son porcentajes, no días.
    public const AL_PORCENTAJE = 'porcentaje';

    // Si el servidor estuvo caído a esa hora, la alerta todavía sale hasta este margen de días.
    private const MARGEN = 1;

    private const DIAS_GUARDADAS = 60;

    /** @var array<string, array{nombre: string, para: string, modulo: string, cuando: string, prendida: bool, numeros: list<int>}> */
    public const CATALOGO = [
        'paquete' => ['nombre' => 'Paquete sin recoger', 'para' => 'El apartamento', 'modulo' => ModulosDelConjunto::PAQUETES, 'cuando' => self::DESPUES, 'prendida' => true, 'numeros' => [3]],
        'reserva' => ['nombre' => 'Reserva próxima', 'para' => 'El apartamento', 'modulo' => ModulosDelConjunto::ZONAS, 'cuando' => self::ANTES, 'prendida' => true, 'numeros' => [1]],
        'mudanza' => ['nombre' => 'Mudanza próxima', 'para' => 'El apartamento', 'modulo' => ModulosDelConjunto::MUDANZAS, 'cuando' => self::ANTES, 'prendida' => true, 'numeros' => [1]],
        'pqrs' => ['nombre' => 'PQRS sin responder', 'para' => 'La administración', 'modulo' => ModulosDelConjunto::PQRS, 'cuando' => self::DESPUES, 'prendida' => true, 'numeros' => [5]],
        'llamado' => ['nombre' => 'Llamado sin respuesta', 'para' => 'El apartamento', 'modulo' => ModulosDelConjunto::CONVIVENCIA, 'cuando' => self::DESPUES, 'prendida' => true, 'numeros' => [3]],
        'cuota' => ['nombre' => 'Cuota por vencer', 'para' => 'Quien ve el estado de cuenta', 'modulo' => ModulosDelConjunto::RECAUDO, 'cuando' => self::ANTES, 'prendida' => true, 'numeros' => [3]],
        'saldo' => ['nombre' => 'Saldo pendiente', 'para' => 'Quien ve el estado de cuenta', 'modulo' => ModulosDelConjunto::RECAUDO, 'cuando' => self::DESPUES, 'prendida' => false, 'numeros' => [5]],
        'asamblea' => ['nombre' => 'Asamblea próxima', 'para' => 'Los propietarios', 'modulo' => ModulosDelConjunto::ASAMBLEA, 'cuando' => self::ANTES, 'prendida' => true, 'numeros' => [7, 1]],
        'presupuesto' => ['nombre' => 'Presupuesto casi agotado', 'para' => 'La administración', 'modulo' => ModulosDelConjunto::CONTABILIDAD, 'cuando' => self::AL_PORCENTAJE, 'prendida' => true, 'numeros' => [90]],
    ];

    private const HORA_DE_FABRICA = '09:00';

    public function __construct(private readonly ModulosDelConjunto $modulos, private readonly CarteraDelConjunto $cartera, private readonly ContabilidadDelConjunto $contabilidad) {}

    // Solo las de los módulos que el conjunto tiene: ofrecer las demás confunde.
    /** @return list<array<string, mixed>> */
    public function lista(int $complexId): array
    {
        $prendidos = $this->modulos->estados($complexId);
        $guardadas = DB::table('complex_alert_settings')->where('complex_id', $complexId)->get()->keyBy('alert');

        return collect(self::CATALOGO)->filter(fn ($a) => $prendidos[$a['modulo']] ?? false)
            ->map(function ($a, $clave) use ($guardadas) {
                $g = $guardadas->get($clave);

                return [
                    'alert' => $clave, 'name' => $a['nombre'], 'for' => $a['para'], 'when' => $a['cuando'],
                    'is_on' => (bool) ($g->is_on ?? $a['prendida']),
                    'numbers' => $g ? array_map(intval(...), json_decode((string) $g->numbers, true)) : $a['numeros'],
                    'sends_at' => substr((string) ($g->sends_at ?? self::HORA_DE_FABRICA), 0, 5),
                ];
            })->values()->all();
    }

    /** @param  array{is_on: bool, numbers: list<int>, sends_at: string}  $datos */
    public function guardar(int $complexId, string $alerta, array $datos): void
    {
        if (! $this->modulos->prendido($complexId, self::CATALOGO[$alerta]['modulo'])) {
            throw new DomainException(ModulosDelConjunto::NO_HABILITADO);
        }
        $h = ComplexNoticeSetting::de($complexId)->paraElPanel();
        if ($datos['sends_at'] < $h['sends_from'] || $datos['sends_at'] >= $h['sends_until']) {
            throw new DomainException("Escoge una hora entre las {$h['sends_from']} y las {$h['sends_until']}, que es cuando salen los avisos de tu conjunto.");
        }
        $dias = collect($datos['numbers'])->map(fn ($n) => (int) $n)->unique()->sortDesc()->values()->all();
        DB::table('complex_alert_settings')->upsert([
            'complex_id' => $complexId, 'alert' => $alerta, 'is_on' => $datos['is_on'], 'numbers' => json_encode($dias),
            'sends_at' => $datos['sends_at'], 'created_at' => now(), 'updated_at' => now(),
        ], ['complex_id', 'alert'], ['is_on', 'numbers', 'sends_at', 'updated_at']);
    }

    /** @param  array<string, mixed>  $datos */
    public function guardarHorario(int $complexId, array $datos): ComplexNoticeSetting
    {
        $fuera = collect($this->lista($complexId))->first(fn ($a) => $a['is_on']
            && ($a['sends_at'] < $datos['sends_from'] || $a['sends_at'] >= $datos['sends_until']));
        if ($fuera !== null) {
            throw new DomainException("La alerta «{$fuera['name']}» sale a las {$fuera['sends_at']} y quedaría por fuera. Cambia primero su hora.");
        }

        return ComplexNoticeSetting::updateOrCreate(['complex_id' => $complexId], $datos);
    }

    // Lo llama el comando de cada cinco minutos. Devuelve cuántas salieron.
    public function enviar(): int
    {
        $ahora = CarbonImmutable::now((string) config('app.timezone'));
        $salieron = 0;
        foreach (DB::table('residential_complexes')->orderBy('id')->pluck('id') as $id) {
            try {
                $salieron += $this->enviarLasDe((int) $id, $ahora);
            } catch (\Throwable $e) {
                // Un conjunto con problemas no puede dejar sin alertas a los demás.
                report($e);
            }
        }

        return $salieron;
    }

    public function podar(): int
    {
        return DB::table('complex_alert_sends')->where('sent_at', '<', now()->subDays(self::DIAS_GUARDADAS))->delete();
    }

    private function enviarLasDe(int $complexId, CarbonImmutable $ahora): int
    {
        if (! ComplexNoticeSetting::de($complexId)->deja($ahora)) {
            return 0;
        }
        $salieron = 0;
        foreach ($this->lista($complexId) as $a) {
            if (! $a['is_on'] || $ahora->format('H:i') < $a['sends_at']) {
                continue;
            }
            foreach ($a['numbers'] as $dias) {
                foreach ($this->pendientes($complexId, $a['alert'], $dias, $ahora) as $p) {
                    $salieron += $this->enviarUna($complexId, $a['alert'], "{$p['id']}:{$dias}", $p) ? 1 : 0;
                }
            }
        }

        return $salieron;
    }

    /** @param array{id: string, quienes: list<int>, tipo: string, mensaje: string, datos: array<string, mixed>} $p */
    private function enviarUna(int $complexId, string $alerta, string $referencia, array $p): bool
    {
        // Si nadie la recibe no se marca: el vecino puede quedar confirmado más tarde.
        if ($p['quienes'] === []) {
            return false;
        }

        return DB::transaction(function () use ($complexId, $alerta, $referencia, $p) {
            // La llave de la tabla decide: dos vueltas a la vez solo dejan pasar una.
            $gano = DB::table('complex_alert_sends')->insertOrIgnore([
                'complex_id' => $complexId, 'alert' => $alerta, 'reference' => $referencia, 'sent_at' => now(),
            ]) === 1;
            if ($gano) {
                AvisarAlConjunto::dispatch($p['quienes'], $p['tipo'], $p['mensaje'], ['complex_id' => $complexId] + $p['datos'])->afterCommit();
            }

            return $gano;
        });
    }

    /** @return iterable<array{id: string, quienes: list<int>, tipo: string, mensaje: string, datos: array<string, mixed>}> */
    private function pendientes(int $complexId, string $alerta, int $dias, CarbonImmutable $ahora): iterable
    {
        return match ($alerta) {
            'paquete' => $this->paquetes($complexId, $dias, $ahora),
            'reserva' => $this->reservas($complexId, $dias, $ahora),
            'mudanza' => $this->mudanzas($complexId, $dias, $ahora),
            'pqrs' => $this->casos($complexId, $dias, $ahora),
            'llamado' => $this->llamados($complexId, $dias, $ahora),
            'cuota' => $this->cuotas($complexId, $dias, $ahora),
            'saldo' => $this->conSaldo($complexId, $dias, $ahora),
            'asamblea' => $this->asambleas($complexId, $dias, $ahora),
            'presupuesto' => $this->presupuestos($complexId, $dias, $ahora),
            default => [],
        };
    }

    private function paquetes(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexPackage::where('complex_id', $complexId)->where('status', ComplexPackage::EN_PORTERIA)
            ->whereBetween('received_at', self::cumplieron($dias, $ahora))->get(['id', 'complex_unit_id', 'received_at']);
        foreach ($filas as $p) {
            yield [
                'id' => "paquete-{$p->id}", 'tipo' => 'paquete_esperando', 'datos' => ['package_id' => (int) $p->id],
                'quienes' => VecinosDelConjunto::deLaUnidad($complexId, (int) $p->complex_unit_id, $p->received_at),
                'mensaje' => 'Tienes un paquete en portería desde hace '.self::enDias($dias).'. Pasa a recogerlo.',
            ];
        }
    }

    private function reservas(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexAreaBooking::query()->join('complex_areas as z', 'z.id', '=', 'complex_area_bookings.complex_area_id')
            ->where('complex_area_bookings.complex_id', $complexId)->where('complex_area_bookings.status', ComplexAreaBooking::CONFIRMADA)
            ->where('starts_at', '>', $ahora)->whereBetween('starts_at', self::elDia($dias, $ahora))
            ->get(['complex_area_bookings.id', 'complex_unit_id', 'starts_at', 'complex_area_bookings.created_at', 'z.name as zona']);
        foreach ($filas as $r) {
            yield [
                // La hora va en la llave: si la mueven, se vuelve a recordar.
                'id' => "reserva-{$r->id}-{$r->starts_at->timestamp}", 'tipo' => 'reserva_proxima', 'datos' => ['booking_id' => (int) $r->id],
                'quienes' => VecinosDelConjunto::deLaUnidad($complexId, (int) $r->complex_unit_id, $r->created_at),
                'mensaje' => 'Reservaste '.$r->getAttribute('zona').' '.self::cuando($r->starts_at, $dias).'.',
            ];
        }
    }

    private function mudanzas(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexMove::where('complex_id', $complexId)->where('status', ComplexMove::CONFIRMADA)
            ->where('starts_at', '>', $ahora)->whereBetween('starts_at', self::elDia($dias, $ahora))->get();
        foreach ($filas as $m) {
            yield [
                'id' => "mudanza-{$m->id}-{$m->starts_at->timestamp}", 'tipo' => 'mudanza_proxima', 'datos' => ['move_id' => $m->id],
                'quienes' => VecinosDelConjunto::deLaUnidad($complexId, $m->complex_unit_id, $m->getAttribute('created_at')),
                'mensaje' => 'Tu turno de mudanza es '.self::cuando($m->starts_at, $dias).'.',
            ];
        }
    }

    private function casos(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexCase::where('complex_id', $complexId)->whereNull('answered_at')->whereIn('status', [ComplexCase::RECIBIDO, ComplexCase::EN_GESTION])
            ->whereBetween('created_at', self::cumplieron($dias, $ahora))->get(['id', 'code']);
        foreach ($filas as $c) {
            yield [
                'id' => "caso-{$c->id}", 'tipo' => 'caso_sin_responder', 'datos' => ['case_id' => $c->id],
                'quienes' => ComplexStaff::administradoresDe($complexId),
                'mensaje' => "El caso {$c->code} lleva ".self::enDias($dias).' sin respuesta.',
            ];
        }
    }

    private function llamados(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexIncident::where('complex_id', $complexId)->where('status', ComplexIncident::ENVIADO)
            ->whereBetween('created_at', self::cumplieron($dias, $ahora))->get(['id', 'code', 'complex_unit_id', 'created_at']);
        foreach ($filas as $l) {
            yield [
                'id' => "llamado-{$l->id}", 'tipo' => 'convivencia', 'datos' => ['incident_id' => $l->id],
                'quienes' => VecinosDelConjunto::deLaUnidad($complexId, $l->complex_unit_id, $l->created_at),
                // Sin el tema: se lee en la pantalla bloqueada.
                'mensaje' => 'La administración espera tu respuesta a un mensaje.',
            ];
        }
    }

    // A quien el corte ya trae en cero, o pagó por adelantado, no se le recuerda.
    private function cuotas(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $vence = $ahora->addDays($dias);
        if (! self::esElDiaDePago($complexId, $vence)) {
            return;
        }
        $saldos = $this->cartera->saldos($complexId);
        foreach ($this->cartera->quienesLaVenPorUnidad($complexId) as $unidad => $quienes) {
            if (($saldos[$unidad] ?? 1) > 0) {
                yield [
                    'id' => "cuota-{$unidad}-".$vence->format('Y-m'), 'tipo' => 'cuota_por_vencer', 'datos' => [], 'quienes' => $quienes,
                    'mensaje' => 'La cuota de administración vence '.($dias === 1 ? 'mañana' : 'el '.$vence->locale('es')->isoFormat('D [de] MMMM')).'.',
                ];
            }
        }
    }

    private function conSaldo(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        // Con un día de margen, por si el servidor estuvo caído a esa hora.
        $vencio = collect([$dias, $dias + self::MARGEN])->map(fn ($d) => $ahora->subDays($d))->first(fn ($f) => self::esElDiaDePago($complexId, $f));
        if ($vencio === null) {
            return;
        }
        $deben = array_filter($this->cartera->saldos($complexId), fn ($s) => $s > 0);
        foreach ($this->cartera->quienesLaVenPorUnidad($complexId, array_keys($deben)) as $unidad => $quienes) {
            yield [
                'id' => "saldo-{$unidad}-".$vencio->format('Y-m'), 'tipo' => 'cartera_actualizada', 'datos' => [], 'quienes' => $quienes,
                // Sin cifras ni la palabra deuda: se lee en la pantalla bloqueada.
                'mensaje' => 'Revisa el estado de cuenta de tu apartamento.',
            ];
        }
    }

    private function asambleas(int $complexId, int $dias, CarbonImmutable $ahora): iterable
    {
        $filas = ComplexAssembly::where('complex_id', $complexId)->where('status', ComplexAssembly::CITADA)
            ->where('starts_at', '>', $ahora)->whereBetween('starts_at', self::elDia($dias, $ahora))->get();
        foreach ($filas as $a) {
            yield [
                'id' => "asamblea-{$a->id}-{$a->starts_at->timestamp}", 'tipo' => 'asamblea_proxima', 'datos' => ['assembly_id' => $a->id],
                'quienes' => AsambleaDelConjunto::losQueParticipan($a),
                'mensaje' => "«{$a->title}» es ".self::cuando($a->starts_at, $dias).'. Confirma si vas o da un poder.',
            ];
        }
    }

    private function presupuestos(int $complexId, int $porcentaje, CarbonImmutable $ahora): iterable
    {
        foreach ($this->contabilidad->presupuesto($complexId, $ahora->year)['categorias'] as $c) {
            if ($c['presupuesto'] > 0 && $c['gastado'] * 100 >= $c['presupuesto'] * $porcentaje) {
                yield [
                    'id' => "presupuesto-{$c['id']}-{$ahora->year}", 'tipo' => 'presupuesto_casi_agotado', 'datos' => [], 'quienes' => ComplexStaff::administradoresDe($complexId),
                    'mensaje' => "Ya se usó el {$porcentaje} % de lo presupuestado para {$c['name']} este año.",
                ];
            }
        }
    }

    private static function esElDiaDePago(int $complexId, CarbonImmutable $fecha): bool
    {
        $dia = ComplexPaymentSetting::de($complexId)->due_day;

        // El día 31, en un mes corto, es el último.
        return $dia !== null && $fecha->day === min($dia, $fecha->daysInMonth);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private static function cumplieron(int $dias, CarbonImmutable $ahora): array
    {
        $dia = $ahora->subDays($dias);

        return [$dia->subDays(self::MARGEN)->startOfDay(), $dia->endOfDay()];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private static function elDia(int $dias, CarbonImmutable $ahora): array
    {
        return [$ahora->addDays($dias)->startOfDay(), $ahora->addDays($dias)->endOfDay()];
    }

    private static function enDias(int $dias): string
    {
        return $dias === 1 ? '1 día' : "{$dias} días";
    }

    private static function cuando(\DateTimeInterface $hora, int $dias): string
    {
        $h = CarbonImmutable::instance($hora)->setTimezone((string) config('app.timezone'));
        $dia = match ($dias) {
            0 => 'hoy', 1 => 'mañana', default => 'el '.$h->locale('es')->isoFormat('dddd D [de] MMMM'),
        };

        return "{$dia} a las ".$h->format('g:i').($h->hour < 12 ? ' a. m.' : ' p. m.');
    }
}
