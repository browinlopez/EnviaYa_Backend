<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Payment\BoldTerminal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Los datáfonos que Bold tiene enlazados a la llave, los guardados y quién lleva cada uno.
class DatafonosDeLaTienda
{
    public function __construct(private readonly BoldDatafono $bold) {}

    /** @return array<string, mixed> */
    public function listar(int $negocio): array
    {
        $guardados = $this->guardados($negocio);
        $deOtras = BoldTerminal::where('business_id', '<>', $negocio)->pluck('serial')->all();
        $error = null;
        $deBold = [];

        if (! $this->bold->configurado()) {
            $error = 'Falta la llave del datáfono de Bold. Pídesela a VeciPa\'Ya.';
        } else {
            try {
                $deBold = $this->bold->terminales();
            } catch (FalloDeLaPasarela|ConnectionException) {
                $error = 'Bold no contestó. Los datáfonos guardados siguen sirviendo.';
            }
        }

        $suyos = array_column($guardados, 'serial');

        return [
            'configurado' => $this->bold->configurado(),
            'error_de_bold' => $error,
            'guardados' => $guardados,
            // Los de otra tienda no se ofrecen: la llave es una sola para todo VeciPa'Ya.
            'disponibles' => array_values(array_map(fn (array $t) => $t + ['guardado' => in_array($t['serial'], $suyos, true)],
                array_filter($deBold, fn (array $t) => ! in_array($t['serial'], $deOtras, true)))),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: bool} el datáfono y si es nuevo */
    public function guardar(int $negocio, string $serial, ?string $nombre): array
    {
        $existente = BoldTerminal::where('serial', $serial)->first();

        if ($existente !== null && (int) $existente->business_id !== $negocio) {
            throw new RuntimeException('Ese datáfono ya lo tiene guardado otra tienda.');
        }

        try {
            $deBold = collect($this->bold->terminales())->firstWhere('serial', $serial);
        } catch (FalloDeLaPasarela|ConnectionException) {
            throw new RuntimeException('Bold no contestó. Intenta de nuevo en un momento.');
        }

        if ($deBold === null) {
            throw new RuntimeException('Bold no tiene ese datáfono conectado. En la app Bold: Conexiones API.');
        }

        $datafono = BoldTerminal::updateOrCreate(['serial' => $serial], [
            'business_id' => $negocio,
            'model' => $deBold['model'],
            'name' => $nombre ?: ($deBold['name'] ?: null),
        ]);

        return [$this->uno($datafono), $existente === null];
    }

    public function quitar(int $negocio, int $id): void
    {
        BoldTerminal::where('business_id', $negocio)->findOrFail($id)->delete();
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
