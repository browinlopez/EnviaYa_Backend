<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Payment\BoldTerminal;
use App\Support\RastroEnAuditoria;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// La cuenta de Bold es una sola: VeciPa'Ya asigna cada datáfono a una tienda y ella lo reparte.
class DatafonosDeLaTienda
{
    public function __construct(private readonly BoldDatafono $bold) {}

    // La tienda ve solo los suyos: ya no escoge entre los de la cuenta, así que no se llama a Bold.
    /** @return array<string, mixed> */
    public function listar(int $negocio): array
    {
        return [
            'configurado' => $this->bold->configurado(),
            'error_de_bold' => $this->bold->configurado() ? null : 'Falta la llave del datáfono de Bold. Pídesela a VeciPa\'Ya.',
            'guardados' => $this->guardados($negocio),
            // El panel de antes la lee; vacía, ya no ofrece «Agregar».
            'disponibles' => [],
        ];
    }

    // Los de la cuenta de Bold con la tienda que tiene cada uno, para que el Administrador escoja.
    /** @return array{configurado: bool, error_de_bold: string|null, data: list<array<string, mixed>>} */
    public function deLaCuenta(): array
    {
        if (! $this->bold->configurado()) {
            return ['configurado' => false, 'error_de_bold' => 'Falta la llave del datáfono de Bold.', 'data' => []];
        }

        try {
            $deBold = $this->bold->terminales();
        } catch (FalloDeLaPasarela|ConnectionException) {
            return ['configurado' => true, 'error_de_bold' => 'Bold no contestó. Intenta de nuevo en un momento.', 'data' => []];
        }

        $asignados = BoldTerminal::query()->join('businesses as b', 'b.id', '=', 'bold_terminals.business_id')
            ->whereIn('bold_terminals.serial', array_column($deBold, 'serial'))
            ->get(['bold_terminals.serial', 'bold_terminals.business_id', 'b.name as business_name'])->keyBy('serial');

        return ['configurado' => true, 'error_de_bold' => null, 'data' => array_map(function (array $t) use ($asignados) {
            $suyo = $asignados->get($t['serial']);

            return $t + ['asignado_a' => $suyo === null ? null
                : ['business_id' => (int) $suyo->business_id, 'nombre' => (string) $suyo->getAttribute('business_name')]];
        }, $deBold)];
    }

    /** @return array{0: array<string, mixed>, 1: bool} el datáfono y si es nuevo en la tienda */
    public function asignarATienda(int $negocio, string $serial, ?string $nombre): array
    {
        $existente = BoldTerminal::where('serial', $serial)->first();

        if ($existente !== null && (int) $existente->business_id !== $negocio) {
            throw new RuntimeException($this->yaEsDeOtra($existente));
        }

        if ($existente !== null) {
            if ($nombre !== null && $nombre !== '') {
                $existente->update(['name' => $nombre]);
            }

            return [$this->uno($existente), false];
        }

        $deBold = $this->deBold($serial);

        try {
            // Una sola línea en Auditoría que diga qué pasó, en vez del «creado» genérico del modelo.
            $datafono = BoldTerminal::withoutAuditing(fn () => BoldTerminal::create(['business_id' => $negocio,
                'serial' => $serial, 'model' => $deBold['model'], 'name' => $nombre ?: ($deBold['name'] ?: null)]));
        } catch (UniqueConstraintViolationException) {
            // Otra persona lo asignó en el mismo instante: el índice único parcial frena el segundo.
            $ganador = BoldTerminal::where('serial', $serial)->first();

            throw new RuntimeException($ganador === null ? 'Ese datáfono cambió. Intenta de nuevo.' : $this->yaEsDeOtra($ganador));
        }

        RastroEnAuditoria::anotar(BoldTerminal::class, (int) $datafono->id, 'asignado_a_la_tienda', [],
            ['business_id' => $negocio, 'serial' => $serial, 'name' => $datafono->nombre()]);

        return [$this->uno($datafono), true];
    }

    /** @return array{datafono: array<string, mixed>, domiciliarios: list<array{id: int, name: string}>} */
    public function quitarDeTienda(int $negocio, int $id): array
    {
        $datafono = BoldTerminal::where('business_id', $negocio)->findOrFail($id);

        // Si se quita con un cobro en el aire, el aviso de Bold llegaría a un datáfono que ya no está.
        if ($this->tieneCobroPendiente($datafono)) {
            throw new RuntimeException('Ese datáfono tiene un cobro pendiente. Espera a que se pague o se anule.');
        }

        $antes = $this->uno($datafono);

        DB::transaction(function () use ($datafono, $antes) {
            DB::table('courier_bold_terminal')->where('bold_terminal_id', $datafono->id)->delete();
            BoldTerminal::withoutAuditing(fn () => $datafono->delete());
            RastroEnAuditoria::anotar(BoldTerminal::class, (int) $datafono->id, 'quitado_de_la_tienda', [
                'business_id' => (int) $datafono->business_id, 'serial' => $datafono->serial, 'name' => $antes['name'],
                'domiciliarios' => array_column($antes['domiciliarios'], 'id'),
            ], []);
        });

        return ['datafono' => $antes, 'domiciliarios' => $antes['domiciliarios']];
    }

    /** @return array<string, mixed> */
    public function renombrar(int $negocio, int $id, ?string $nombre): array
    {
        $datafono = BoldTerminal::where('business_id', $negocio)->findOrFail($id);
        $datafono->update(['name' => $nombre !== null && $nombre !== '' ? $nombre : null]);

        return $this->uno($datafono);
    }

    // Solo toca los datáfonos de esta tienda: los que el domiciliario lleve de otra se quedan.
    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>|null null si el domiciliario no es de la tienda
     */
    public function asignar(int $negocio, int $domiciliario, array $ids): ?array
    {
        $suyo = DB::table('business_couriers')->where('business_id', $negocio)->where('courier_id', $domiciliario)
            ->where('status', 1)->exists();

        if (! $suyo) {
            return null;
        }

        $deLaTienda = BoldTerminal::where('business_id', $negocio)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (array_diff($ids, $deLaTienda) !== []) {
            throw new RuntimeException('Uno de esos datáfonos no es de tu tienda.');
        }

        DB::transaction(function () use ($domiciliario, $ids, $deLaTienda) {
            DB::table('courier_bold_terminal')->where('courier_id', $domiciliario)->whereIn('bold_terminal_id', $deLaTienda)->delete();
            DB::table('courier_bold_terminal')->insert(array_map(
                fn (int $id) => ['courier_id' => $domiciliario, 'bold_terminal_id' => $id], array_values(array_unique($ids))));
        });

        return BoldTerminal::whereIn('id', $ids)->orderBy('id')->get()->map(fn (BoldTerminal $d) => $d->forma())->values()->all();
    }

    // Lo que lleva un domiciliario, de todas sus tiendas: soporte y Contabilidad lo leen en el panel.
    /** @return list<array<string, mixed>> */
    public function deDomiciliario(int $domiciliario): array
    {
        return BoldTerminal::query()->join('courier_bold_terminal as cb', 'cb.bold_terminal_id', '=', 'bold_terminals.id')
            ->leftJoin('businesses as b', 'b.id', '=', 'bold_terminals.business_id')
            ->where('cb.courier_id', $domiciliario)->orderBy('bold_terminals.id')
            ->get(['bold_terminals.*', 'b.name as business_name'])
            ->map(fn (BoldTerminal $d) => $d->forma() + ['business_id' => (int) $d->business_id,
                'business_name' => $d->getAttribute('business_name'), 'created_at' => $d->created_at?->toIso8601String()])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function guardados(int $negocio): array
    {
        $datafonos = BoldTerminal::where('business_id', $negocio)->orderBy('id')->get();
        $quienes = $this->quienesLlevan($datafonos->pluck('id')->all());

        return $datafonos->map(fn (BoldTerminal $d) => $d->forma() + ['domiciliarios' => $quienes[$d->id] ?? [],
            'created_at' => $d->created_at?->toIso8601String()])->values()->all();
    }

    /** @return array{model: string, serial: string, name: string, status: string} */
    private function deBold(string $serial): array
    {
        if (! $this->bold->configurado()) {
            throw new RuntimeException('Falta la llave del datáfono de Bold.');
        }

        try {
            $deBold = collect($this->bold->terminales())->firstWhere('serial', $serial);
        } catch (FalloDeLaPasarela|ConnectionException) {
            throw new RuntimeException('Bold no contestó. Intenta de nuevo en un momento.');
        }

        return $deBold ?? throw new RuntimeException('Bold no tiene ese datáfono conectado. En la app Bold: Conexiones API.');
    }

    private function yaEsDeOtra(BoldTerminal $datafono): string
    {
        $tienda = (string) DB::table('businesses')->where('id', $datafono->business_id)->value('name');

        return "Ese datáfono ya está asignado a {$tienda}. Quítaselo primero.";
    }

    private function tieneCobroPendiente(BoldTerminal $datafono): bool
    {
        return DB::table('payments as p')->join('payment_intents as i', 'i.id', '=', 'p.payment_intent_id')
            ->where('p.business_id', $datafono->business_id)->where('p.status', 'pending')
            ->where('p.payment_method_id', PagoEnLinea::DATAFONO)
            ->whereRaw("i.payload->'datafono'->>'id' = ?", [(string) $datafono->id])->exists();
    }

    /** @return array<string, mixed> */
    private function uno(BoldTerminal $d): array
    {
        return $d->forma() + ['domiciliarios' => $this->quienesLlevan([$d->id])[$d->id] ?? []];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<array{id: int, name: string}>>
     */
    private function quienesLlevan(array $ids): array
    {
        return DB::table('courier_bold_terminal as cb')->join('couriers as c', 'c.id', '=', 'cb.courier_id')
            ->join('users as u', 'u.id', '=', 'c.user_id')->whereIn('cb.bold_terminal_id', $ids)
            ->orderBy('u.name')->get(['cb.bold_terminal_id', 'c.id', 'u.name'])
            ->groupBy('bold_terminal_id')
            ->map(fn ($filas) => $filas->map(fn ($q) => ['id' => (int) $q->id, 'name' => (string) $q->name])->values()->all())
            ->all();
    }
}
