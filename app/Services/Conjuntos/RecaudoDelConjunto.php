<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexPayment;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Models\Conjunto\ComplexStaff;
use App\Services\FotosDeCasos;
use App\Support\PdfDeMarca;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

// Los pagos de la administración. La plata llega a la cuenta del conjunto; aquí solo se anota.
final class RecaudoDelConjunto
{
    // Más comprobantes en un solo archivo no caben en una respuesta.
    private const TOPE_DEL_ZIP = 300;

    private const MINUTOS_DEL_RECIBO = 60;

    public function __construct(
        private readonly CarteraDelConjunto $cartera,
        private readonly UnidadDelConjunto $unidades,
        private readonly FotosDeCasos $archivos,
    ) {}

    // La única cuenta del saldo: lo de antes del corte ya viene descontado en el Excel.
    public static function pagadoDespuesDe(int $complexId, string $corte): Builder
    {
        return DB::table('complex_payments')->where('complex_id', $complexId)->where('status', ComplexPayment::CONFIRMADO)
            ->where('paid_on', '>', $corte)->groupBy('complex_unit_id')->selectRaw('complex_unit_id, sum(amount) as pagado');
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function lista(int $complexId, array $f): array
    {
        $porPagina = (int) ($f['por_pagina'] ?? 25);
        $pagina = (int) ($f['pagina'] ?? 1);
        $mes = CarbonImmutable::parse(($f['mes'] ?? now((string) config('app.timezone'))->format('Y-m')).'-01');
        $q = $this->conApartamento($complexId)
            ->when($f['estado'] ?? null, fn ($w, $x) => $w->where('p.status', $x))
            // Los que esperan respuesta salen todos: uno viejo no se puede perder al cambiar de mes.
            ->when(($f['estado'] ?? null) !== ComplexPayment::POR_CONFIRMAR, fn ($w) => $w
                ->whereBetween('p.paid_on', [$mes->toDateString(), $mes->endOfMonth()->toDateString()]))
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)));
        $total = (clone $q)->count();
        $t = DB::table('complex_payments')->where('complex_id', $complexId)
            ->selectRaw('count(*) filter (where status = ?) as esperan', [ComplexPayment::POR_CONFIRMAR])
            ->selectRaw('count(*) filter (where status = ? and paid_on between ? and ?) as pagos', [ComplexPayment::CONFIRMADO, $mes->toDateString(), $mes->endOfMonth()->toDateString()])
            ->selectRaw('coalesce(sum(amount) filter (where status = ? and paid_on between ? and ?), 0) as recaudado', [ComplexPayment::CONFIRMADO, $mes->toDateString(), $mes->endOfMonth()->toDateString()])
            ->first();

        return [
            'data' => $q->orderByDesc('p.id')->forPage($pagina, $porPagina)->get($this->columnas())->map(fn ($p) => $this->fila($p))->values()->all(),
            'totales' => ['por_confirmar' => (int) $t->esperan, 'pagos_del_mes' => (int) $t->pagos, 'recaudado_del_mes' => (float) $t->recaudado, 'mes' => $mes->format('Y-m')],
            'ajustes' => ComplexPaymentSetting::de($complexId)->ficha(),
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    /** @return array<string, mixed>|null */
    public function uno(int $complexId, int $id): ?array
    {
        $p = $this->conApartamento($complexId)->where('p.id', $id)->first([...$this->columnas(), 'p.complex_unit_id']);
        if ($p === null) {
            return null;
        }
        $corte = $this->corteVigente($complexId);

        return $this->fila($p) + [
            'comprobantes' => $this->archivos->conTipo(FotosDeCasos::DE_UN_PAGO, $id),
            // Dos pagos con el mismo valor y día suelen ser el mismo comprobante enviado dos veces.
            'parecido' => $p->status === ComplexPayment::POR_CONFIRMAR ? $this->parecido($p) : null,
            'corte' => $corte,
            'baja_el_saldo' => $corte === null || Carbon::parse($p->paid_on)->toDateString() > $corte,
        ];
    }

    /** @param  array<string, mixed>  $datos */
    public function guardarAjustes(int $complexId, int $quien, array $datos): ComplexPaymentSetting
    {
        return DB::transaction(function () use ($complexId, $quien, $datos) {
            $this->candado($complexId);
            $a = ComplexPaymentSetting::de($complexId)->fill($datos);
            $cambioLaCuenta = $a->isDirty(ComplexPaymentSetting::DE_LA_CUENTA);
            $a->save();
            if ($cambioLaCuenta) {
                $nombre = (string) DB::table('users')->where('id', $quien)->value('name');
                // También a quien lo hizo: si no fue esa persona, así se entera.
                AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($complexId), 'cuenta_de_pago_cambiada',
                    "{$nombre} cambió la cuenta a la que pagan los vecinos. Si no lo esperabas, revísala ya.", ['complex_id' => $complexId])->afterCommit();
            }

            return $a;
        });
    }

    /** @return array<string, mixed> */
    public function delVecino(MiResidencia $r, int $quien): array
    {
        $a = ComplexPaymentSetting::de($r->complexId);
        $pagos = $this->suyos($r, $quien)->orderByDesc('id')->limit(36)->get();

        return [
            'como_pagar' => $a->dicenComoPagar() ? $a->ficha() : null, 'due_day' => $a->due_day,
            'pagos' => $pagos->map(fn (ComplexPayment $p) => [
                'id' => $p->id, 'amount' => (float) $p->amount, 'paid_on' => $p->paid_on->toDateString(), 'method' => $p->method,
                'status' => $p->status, 'decision_note' => $p->decision_note, 'receipt' => $p->recibo(), 'receipt_url' => self::enlaceDelRecibo($p),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<UploadedFile>  $comprobantes
     */
    public function reporta(MiResidencia $r, int $quien, array $datos, array $comprobantes): ComplexPayment
    {
        return DB::transaction(function () use ($r, $quien, $datos, $comprobantes) {
            $this->candado($r->complexId);
            $igual = ComplexPayment::where('complex_unit_id', $r->unidadId)->where('status', ComplexPayment::POR_CONFIRMAR)
                ->where('amount', $datos['amount'])->where('paid_on', $datos['paid_on'])->exists();
            if ($igual) {
                throw new DomainException('Ese pago ya lo enviaron y la administración lo está revisando.');
            }
            $p = ComplexPayment::create([
                'complex_id' => $r->complexId, 'complex_unit_id' => $r->unidadId, 'amount' => $datos['amount'], 'paid_on' => $datos['paid_on'],
                'method' => $datos['method'], 'channel' => ComplexPayment::DE_LA_APP, 'reference' => $datos['reference'] ?? null,
                'note' => $datos['note'] ?? null, 'status' => ComplexPayment::POR_CONFIRMAR, 'created_by' => $quien,
            ]);
            $this->archivos->guardar(FotosDeCasos::DE_UN_PAGO, $p->id, $comprobantes, $quien);
            AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($r->complexId), 'pago_por_confirmar',
                "El apartamento {$r->apartamento} de la torre {$r->torre} envió un pago.", self::datos($p))->afterCommit();

            return $p;
        });
    }

    // Efectivo en la oficina o un pago que se vio en el banco: nace confirmado, con su recibo.
    /** @param  array<string, mixed>  $datos */
    public function anotar(int $complexId, int $quien, array $datos): ComplexPayment
    {
        return DB::transaction(function () use ($complexId, $quien, $datos) {
            $this->candado($complexId);
            $unidad = $this->unidadQueExiste($complexId, (string) $datos['tower'], (string) $datos['apartment']);
            $p = ComplexPayment::create([
                'complex_id' => $complexId, 'complex_unit_id' => $unidad, 'amount' => $datos['amount'], 'paid_on' => $datos['paid_on'],
                'method' => $datos['method'], 'channel' => ComplexPayment::DE_LA_ADMINISTRACION, 'reference' => $datos['reference'] ?? null,
                'note' => $datos['note'] ?? null, 'status' => ComplexPayment::CONFIRMADO, 'receipt_number' => $this->siguienteRecibo($complexId),
                'created_by' => $quien, 'decided_by' => $quien, 'decided_at' => now(),
            ]);
            $this->avisarAlApartamento($p, 'La administración registró un pago de tu apartamento. Ya tienes el recibo.');

            return $p;
        });
    }

    public function confirmar(int $complexId, int $id, int $quien): ?ComplexPayment
    {
        return $this->decidir($complexId, $id, [ComplexPayment::POR_CONFIRMAR], function (ComplexPayment $p) use ($complexId, $quien) {
            $p->update(['status' => ComplexPayment::CONFIRMADO, 'receipt_number' => $this->siguienteRecibo($complexId), 'decided_by' => $quien, 'decided_at' => now()]);
            $this->avisarAQuienPago($p, 'La administración confirmó tu pago. Ya tienes el recibo.');
        });
    }

    public function rechazar(int $complexId, int $id, int $quien, string $motivo): ?ComplexPayment
    {
        return $this->decidir($complexId, $id, [ComplexPayment::POR_CONFIRMAR], function (ComplexPayment $p) use ($quien, $motivo) {
            $p->update(['status' => ComplexPayment::RECHAZADO, 'decision_note' => $motivo, 'decided_by' => $quien, 'decided_at' => now()]);
            $this->avisarAQuienPago($p, 'La administración no pudo confirmar tu pago. Mira por qué y envíalo otra vez.');
        });
    }

    // Se confirmó por error: el recibo queda anulado con su número y el saldo vuelve a subir.
    public function anular(int $complexId, int $id, int $quien, string $motivo): ?ComplexPayment
    {
        return $this->decidir($complexId, $id, [ComplexPayment::CONFIRMADO], function (ComplexPayment $p) use ($quien, $motivo) {
            $p->update(['status' => ComplexPayment::ANULADO, 'decision_note' => $motivo, 'decided_by' => $quien, 'voided_at' => now()]);
            $this->avisarAQuienPago($p, 'La administración anuló un pago que había confirmado. Mira el motivo.');
        });
    }

    // Los archivos del mes en un solo .zip, para guardarlos antes de que se borren.
    public function comprobantesDelMes(int $complexId, string $mes): ?string
    {
        $dia = CarbonImmutable::parse("{$mes}-01");
        $archivos = $this->conApartamento($complexId)->join('media_files as m', 'm.entity_id', '=', 'p.id')
            ->where('m.entity_type', FotosDeCasos::DE_UN_PAGO)->whereBetween('p.paid_on', [$dia->toDateString(), $dia->endOfMonth()->toDateString()])
            ->orderBy('p.id')->limit(self::TOPE_DEL_ZIP + 1)->get(['m.object_key', 'm.id', 'p.paid_on', 'p.status', 't.code', 'u.unit_code']);
        if ($archivos->count() > self::TOPE_DEL_ZIP) {
            throw new DomainException('Ese mes tiene más de '.self::TOPE_DEL_ZIP.' comprobantes: descárgalos desde cada pago.');
        }

        return $archivos->isEmpty() ? null : $this->archivos->enZip($archivos->mapWithKeys(fn ($a) => [
            sprintf('torre-%s-apto-%s_%s_%s_%d.%s', $a->code, $a->unit_code, Carbon::parse($a->paid_on)->toDateString(), $a->status, $a->id, pathinfo((string) $a->object_key, PATHINFO_EXTENSION)) => (string) $a->object_key,
        ])->all());
    }

    // El enlace firmado abre el PDF sin sesión: así lo abre el visor del celular.
    public static function enlaceDelRecibo(ComplexPayment $p): ?string
    {
        return $p->status !== ComplexPayment::CONFIRMADO ? null : rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            'recibos-del-conjunto.pdf', now()->addMinutes(self::MINUTOS_DEL_RECIBO), ['id' => $p->id], absolute: false,
        );
    }

    public function reciboEnPdf(int $id): ?string
    {
        $p = ComplexPayment::whereKey($id)->where('status', ComplexPayment::CONFIRMADO)->first();
        if ($p === null) {
            return null;
        }
        $conjunto = DB::table('residential_complexes')->where('id', $p->complex_id)->first();
        $apto = DB::table('complex_units as u')->join('complex_towers as t', 't.id', '=', 'u.tower_id')->where('u.id', $p->complex_unit_id)->first(['t.code', 'u.unit_code']);

        return PdfDeMarca::generar(fn () => view('documentos.recibo-del-conjunto', ['p' => $p, 'conjunto' => $conjunto, 'apto' => $apto])->render(), [0, 0, 396, 500], numerar: false);
    }

    /**
     * @param  list<string>  $desde
     * @param  callable(ComplexPayment): void  $hacer
     */
    private function decidir(int $complexId, int $id, array $desde, callable $hacer): ?ComplexPayment
    {
        return DB::transaction(function () use ($complexId, $id, $desde, $hacer) {
            $this->candado($complexId);
            $p = ComplexPayment::where('complex_id', $complexId)->whereKey($id)->lockForUpdate()->first();
            if ($p === null) {
                return null;
            }
            if (! in_array($p->status, $desde, true)) {
                throw new DomainException('Ese pago ya cambió: '.str_replace('_', ' ', $p->status).'. Actualiza la página.');
            }
            $hacer($p);

            return $p;
        });
    }

    // El candado también da el consecutivo: dos confirmaciones a la vez no toman el mismo recibo.
    private function candado(int $complexId): void
    {
        DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
    }

    private function siguienteRecibo(int $complexId): int
    {
        return (int) DB::table('complex_payments')->where('complex_id', $complexId)->max('receipt_number') + 1;
    }

    private function corteVigente(int $complexId): ?string
    {
        return ComplexBalanceSheet::where('complex_id', $complexId)->where('is_current', true)->first()?->cutoff_date->toDateString();
    }

    // Quien puede ver la cuenta ve todos los del apartamento desde que vive ahí; los demás, los suyos.
    /** @return \Illuminate\Database\Eloquent\Builder<ComplexPayment> */
    private function suyos(MiResidencia $r, int $quien): \Illuminate\Database\Eloquent\Builder
    {
        $laVe = $this->cartera->laVe($r, $quien);

        return ComplexPayment::where('complex_unit_id', $r->unidadId)->where('created_at', '>=', $r->desde)
            ->when(! $laVe, fn ($q) => $q->where('created_by', $quien));
    }

    private function unidadQueExiste(int $complexId, string $torre, string $apto): int
    {
        $this->cartera->queQuepa($complexId, $torre, $apto);

        return (int) $this->unidades->buscarOCrear($complexId, $torre, $apto);
    }

    /** @return array{id: int, status: string}|null */
    private function parecido(object $p): ?array
    {
        $otro = DB::table('complex_payments')->where('complex_unit_id', $p->complex_unit_id)->where('id', '<>', $p->id)
            ->where('amount', $p->amount)->where('paid_on', $p->paid_on)
            ->whereIn('status', [ComplexPayment::POR_CONFIRMAR, ComplexPayment::CONFIRMADO])->orderBy('id')->first(['id', 'status']);

        return $otro === null ? null : ['id' => (int) $otro->id, 'status' => (string) $otro->status];
    }

    private function conApartamento(int $complexId): Builder
    {
        return DB::table('complex_payments as p')->join('complex_units as u', 'u.id', '=', 'p.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')->leftJoin('users as q', 'q.id', '=', 'p.created_by')
            ->leftJoin('users as d', 'd.id', '=', 'p.decided_by')->where('p.complex_id', $complexId);
    }

    /** @return list<string> */
    private function columnas(): array
    {
        return ['p.id', 'p.amount', 'p.paid_on', 'p.method', 'p.channel', 'p.reference', 'p.note', 'p.status', 'p.receipt_number',
            'p.decision_note', 'p.decided_at', 'p.created_at', 't.code as tower', 'u.unit_code', 'q.name as quien', 'd.name as decidio'];
    }

    /** @return array<string, mixed> */
    private function fila(object $p): array
    {
        $pago = (new ComplexPayment)->forceFill(['id' => $p->id, 'status' => $p->status, 'receipt_number' => $p->receipt_number]);

        return [
            'id' => (int) $p->id, 'tower' => $p->tower, 'apartment' => $p->unit_code, 'amount' => (float) $p->amount,
            'paid_on' => Carbon::parse($p->paid_on)->toDateString(), 'method' => $p->method, 'channel' => $p->channel,
            'reference' => $p->reference, 'note' => $p->note, 'status' => $p->status, 'decision_note' => $p->decision_note,
            'by' => $p->quien, 'decided_by' => $p->decidio, 'decided_at' => $p->decided_at ? Carbon::parse($p->decided_at)->toIso8601String() : null,
            'created_at' => Carbon::parse($p->created_at)->toIso8601String(),
            'receipt' => $pago->recibo(), 'receipt_url' => self::enlaceDelRecibo($pago),
            'files_until' => $p->decided_at ? Carbon::parse($p->decided_at)->addDays(FotosDeCasos::DIAS)->toDateString() : null,
        ];
    }

    private function avisarAQuienPago(ComplexPayment $p, string $mensaje): void
    {
        $quienes = $p->channel === ComplexPayment::DE_LA_APP && $p->created_by !== null
            ? array_values(array_intersect(VecinosDelConjunto::deLaUnidad($p->complex_id, $p->complex_unit_id, $p->created_at), [$p->created_by]))
            : $this->cartera->quienesLaVenEn($p->complex_id, $p->complex_unit_id);
        $this->avisar($p, $quienes, $mensaje);
    }

    private function avisarAlApartamento(ComplexPayment $p, string $mensaje): void
    {
        $this->avisar($p, $this->cartera->quienesLaVenEn($p->complex_id, $p->complex_unit_id), $mensaje);
    }

    // Sin cifras: el aviso sale en la pantalla bloqueada.
    /** @param  list<int>  $quienes */
    private function avisar(ComplexPayment $p, array $quienes, string $mensaje): void
    {
        if ($quienes !== []) {
            AvisarAlConjunto::dispatch($quienes, 'pago_de_administracion', $mensaje, self::datos($p))->afterCommit();
        }
    }

    /** @return array{complex_id: int, payment_id: int} */
    private static function datos(ComplexPayment $p): array
    {
        return ['complex_id' => $p->complex_id, 'payment_id' => $p->id];
    }
}
